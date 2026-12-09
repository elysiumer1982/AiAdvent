#!/usr/bin/env node
// MCP server: download Grafana Loki logs for a full time range.
//
// Grafana's log download stops at 5000 lines ("Line limit reached"), which can
// cover only a fraction of a day. This server queries the Loki datasource
// through Grafana, and whenever a range returns a full page it splits the range
// in half and queries both halves, recursively, until every chunk is below the
// limit. The result is one NDJSON file plus a manifest with coverage details.
//
// Auth (Grafana is behind Dex SSO):
//   GRAFANA_TOKEN        service-account token, sent as Bearer
//   GRAFANA_TOKEN_FILE   file containing the token
//   GRAFANA_COOKIE       full Cookie header from a logged-in browser
//   GRAFANA_COOKIE_FILE  file containing the cookie header
//   GRAFANA_USER / GRAFANA_PASSWORD  basic auth, if enabled
//
// Config:
//   GRAFANA_URL            default https://grafana-os1c-polaris-prod-01.apps.lmru.tech
//   GRAFANA_DATASOURCE_UID default chlog-loki
//   GRAFANA_ORG_ID         default 1
//   GRAFANA_LOG_ROOT       default E:\downloads\logs\grafana
//
// Protocol: MCP over stdio, one JSON-RPC 2.0 message per line.

'use strict';

const fs = require('fs');
const path = require('path');
const readline = require('readline');

const BASE = (process.env.GRAFANA_URL || 'https://grafana-os1c-polaris-prod-01.apps.lmru.tech').replace(/\/+$/, '');
const DATASOURCE = process.env.GRAFANA_DATASOURCE_UID || 'chlog-loki';
const ORG_ID = process.env.GRAFANA_ORG_ID || '1';
const LOG_ROOT = path.resolve(process.env.GRAFANA_LOG_ROOT || 'E:\\downloads\\logs\\grafana');
const DEFAULT_QUERY = '{namespace="allure"}';
const DEFAULT_LIMIT = 5000;
const MAX_LIMIT = 5000;
const REQUEST_TIMEOUT_MS = 120000;
const MIN_SPAN_NS = 1000000n; // 1 ms; below this a time split cannot help
const MAX_DEPTH = 24;

function int(value, fallback, min, max) {
  const n = Number(value);
  const v = Number.isFinite(n) ? Math.trunc(n) : fallback;
  return Math.max(min, Math.min(max, v));
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function readSecret(valueEnv, fileEnv) {
  const direct = (process.env[valueEnv] || '').trim();
  if (direct !== '') { return direct; }
  const file = (process.env[fileEnv] || '').trim();
  if (file === '' || !fs.existsSync(file)) { return ''; }
  return fs.readFileSync(file, 'utf8').trim();
}

function authHeaders() {
  const headers = { Accept: 'application/json', 'X-Grafana-Org-Id': ORG_ID };
  const token = readSecret('GRAFANA_TOKEN', 'GRAFANA_TOKEN_FILE');
  const cookie = readSecret('GRAFANA_COOKIE', 'GRAFANA_COOKIE_FILE');
  const user = (process.env.GRAFANA_USER || '').trim();
  const pass = process.env.GRAFANA_PASSWORD || '';
  if (token !== '') {
    headers.Authorization = 'Bearer ' + token.replace(/^Bearer\s+/i, '');
  } else if (cookie !== '') {
    headers.Cookie = cookie;
  } else if (user !== '') {
    headers.Authorization = 'Basic ' + Buffer.from(user + ':' + pass, 'utf8').toString('base64');
  }
  return headers;
}

function hasAuth() {
  return Boolean(
    readSecret('GRAFANA_TOKEN', 'GRAFANA_TOKEN_FILE')
    || readSecret('GRAFANA_COOKIE', 'GRAFANA_COOKIE_FILE')
    || (process.env.GRAFANA_USER || '').trim()
  );
}

// Converts RFC3339, epoch seconds, epoch milliseconds or epoch nanoseconds to
// BigInt nanoseconds (Loki's unit).
function toNs(value, label) {
  if (value === undefined || value === null || value === '') {
    throw new Error('Missing ' + label + ' time.');
  }
  const text = String(value).trim();
  if (/^\d+$/.test(text)) {
    const digits = text.length;
    if (digits <= 10) { return BigInt(text) * 1000000000n; }
    if (digits <= 13) { return BigInt(text) * 1000000n; }
    if (digits <= 16) { return BigInt(text) * 1000n; }
    return BigInt(text);
  }
  const ms = Date.parse(text);
  if (!Number.isFinite(ms)) {
    throw new Error('Invalid ' + label + ' time: ' + text);
  }
  return BigInt(ms) * 1000000n;
}

function isoOf(ns) {
  return new Date(Number(ns / 1000000n)).toISOString();
}

function fileStamp(ns) {
  return isoOf(ns).replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z');
}

async function grafanaFetch(url, attempts) {
  const maxAttempts = attempts || 3;
  let lastError = null;
  for (let attempt = 0; attempt < maxAttempts; attempt++) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
    let response;
    try {
      response = await fetch(url, {
        method: 'GET',
        headers: authHeaders(),
        redirect: 'manual',
        signal: controller.signal,
      });
    } catch (error) {
      lastError = error;
      if (attempt < maxAttempts - 1) { await sleep(1000 * Math.pow(2, attempt)); continue; }
      throw new Error('Grafana request failed: ' + (error && error.message ? error.message : String(error)));
    } finally {
      clearTimeout(timer);
    }

    if ([301, 302, 303, 307, 308].includes(response.status)) {
      throw new Error(
        'Authentication required: Grafana redirected to SSO. Set GRAFANA_TOKEN '
        + '(service-account token) or GRAFANA_COOKIE (browser Cookie header).'
      );
    }
    if (response.status === 401 || response.status === 403) {
      throw new Error('Grafana denied access (HTTP ' + response.status + '). The token or cookie is missing, expired, or lacks permission for datasource "' + DATASOURCE + '".');
    }
    if (response.status === 429 || response.status >= 500) {
      const text = await response.text().catch(() => '');
      lastError = new Error('Grafana HTTP ' + response.status + (text ? ': ' + text.slice(0, 300) : ''));
      if (attempt < maxAttempts - 1) { await sleep(1000 * Math.pow(2, attempt)); continue; }
      throw lastError;
    }
    if (!response.ok) {
      const text = await response.text().catch(() => '');
      throw new Error('Grafana HTTP ' + response.status + (text ? ': ' + text.slice(0, 300) : ''));
    }
    return response;
  }
  throw lastError || new Error('Grafana request failed.');
}

async function lokiQuery(startNs, endNs, query, limit, direction) {
  const params = new URLSearchParams({
    query,
    start: startNs.toString(),
    end: endNs.toString(),
    limit: String(limit),
    direction,
  });
  const url = BASE + '/api/datasources/proxy/uid/' + encodeURIComponent(DATASOURCE)
    + '/loki/api/v1/query_range?' + params.toString();
  const response = await grafanaFetch(url);
  const body = await response.text();
  let data;
  try {
    data = JSON.parse(body);
  } catch (e) {
    throw new Error('Grafana returned non-JSON: ' + body.slice(0, 200));
  }
  if (data.status && data.status !== 'success') {
    throw new Error('Loki error: ' + (data.error || data.message || data.status));
  }
  const result = (data.data && data.data.result) || [];
  const entries = [];
  for (const stream of result) {
    const labels = stream.stream || {};
    for (const value of stream.values || []) {
      if (!Array.isArray(value) || value.length < 2) { continue; }
      let ns;
      try { ns = BigInt(value[0]); } catch (e) { continue; }
      entries.push({ ns, line: String(value[1]), labels });
    }
  }
  entries.sort((a, b) => (a.ns < b.ns ? -1 : a.ns > b.ns ? 1 : 0));
  return entries;
}

function safeOutDir(input) {
  const dir = input
    ? path.resolve(LOG_ROOT, String(input))
    : LOG_ROOT;
  const rel = path.relative(LOG_ROOT, dir);
  if (rel !== '' && (rel.startsWith('..') || path.isAbsolute(rel))) {
    throw new Error('out_dir must stay inside ' + LOG_ROOT);
  }
  return dir;
}

async function downloadLogs(args) {
  if (!hasAuth()) {
    throw new Error('No Grafana credential configured. Set GRAFANA_TOKEN / GRAFANA_TOKEN_FILE (service-account token) or GRAFANA_COOKIE / GRAFANA_COOKIE_FILE.');
  }
  const query = String(args.query || DEFAULT_QUERY).trim() || DEFAULT_QUERY;
  const limit = int(args.limit, DEFAULT_LIMIT, 1, MAX_LIMIT);
  const direction = args.direction === 'backward' ? 'backward' : 'forward';
  const startNs = toNs(args.start, 'start');
  const endNs = toNs(args.end, 'end');
  if (endNs <= startNs) {
    throw new Error('end must be later than start.');
  }
  const outDir = safeOutDir(args.out_dir);
  fs.mkdirSync(outDir, { recursive: true });

  const stamp = fileStamp(startNs) + '_' + fileStamp(endNs);
  const fileName = 'loki_' + stamp + '.ndjson';
  const outFile = path.join(outDir, fileName);
  const manifestFile = path.join(outDir, 'loki_' + stamp + '.manifest.json');
  const fd = fs.openSync(outFile, 'w');
  const startedAt = Date.now();
  const state = {
    query,
    limit,
    direction,
    chunks: 0,
    lines: 0,
    bytes: 0,
    partial: [],
    maxLines: int(args.max_lines, 2000000, 1, 5000000),
    maxChunks: int(args.max_chunks, 256, 1, 2000),
  };

  function emit(entries, rangeStart, rangeEnd) {
    for (const entry of entries) {
      if (state.lines >= state.maxLines) {
        throw new Error('Line cap reached (' + state.maxLines + '). Narrow the range or raise max_lines.');
      }
      const record = JSON.stringify({
        ts: isoOf(entry.ns),
        ns: entry.ns.toString(),
        labels: entry.labels,
        line: entry.line,
      });
      fs.writeSync(fd, record + '\n');
      state.lines++;
      state.bytes += Buffer.byteLength(record, 'utf8') + 1;
    }
  }

  async function walk(rangeStart, rangeEnd, depth) {
    if (state.chunks >= state.maxChunks) {
      state.partial.push({ start: isoOf(rangeStart), end: isoOf(rangeEnd), reason: 'max_chunks' });
      return;
    }
    const entries = await lokiQuery(rangeStart, rangeEnd, query, limit, direction);
    state.chunks++;
    if (entries.length < limit) {
      emit(entries, rangeStart, rangeEnd);
      return;
    }
    const span = rangeEnd - rangeStart;
    if (span <= MIN_SPAN_NS || depth >= MAX_DEPTH) {
      // Cannot split further. Keep the page and flag the range as partial.
      emit(entries, rangeStart, rangeEnd);
      state.partial.push({ start: isoOf(rangeStart), end: isoOf(rangeEnd), reason: 'limit_at_min_span' });
      return;
    }
    const mid = rangeStart + span / 2n;
    await walk(rangeStart, mid, depth + 1);
    await walk(mid + 1n, rangeEnd, depth + 1);
  }

  try {
    await walk(startNs, endNs, 0);
  } finally {
    fs.closeSync(fd);
  }

  const manifest = {
    status: state.partial.length === 0 ? 'complete' : 'partial',
    grafana: BASE,
    datasource: DATASOURCE,
    query,
    direction,
    start: isoOf(startNs),
    end: isoOf(endNs),
    start_ns: startNs.toString(),
    end_ns: endNs.toString(),
    limit_per_request: limit,
    chunks: state.chunks,
    lines: state.lines,
    bytes: state.bytes,
    seconds: Math.round((Date.now() - startedAt) / 100) / 10,
    file: outFile,
    partial_ranges: state.partial,
    created_at: new Date().toISOString(),
  };
  fs.writeFileSync(manifestFile, JSON.stringify(manifest, null, 2), 'utf8');

  const summary = [
    'download: ' + manifest.status,
    'query: ' + query,
    'range: ' + manifest.start + ' .. ' + manifest.end,
    'chunks: ' + manifest.chunks,
    'lines: ' + manifest.lines,
    'bytes: ' + manifest.bytes,
    'seconds: ' + manifest.seconds,
    'file: ' + outFile,
    'manifest: ' + manifestFile,
  ];
  if (state.partial.length > 0) {
    summary.push('partial_ranges: ' + state.partial.length + ' (see manifest)');
  }
  return summary.join('\n');
}

async function queryLogs(args) {
  if (!hasAuth()) {
    throw new Error('No Grafana credential configured. Set GRAFANA_TOKEN / GRAFANA_TOKEN_FILE or GRAFANA_COOKIE / GRAFANA_COOKIE_FILE.');
  }
  const query = String(args.query || DEFAULT_QUERY).trim() || DEFAULT_QUERY;
  const limit = int(args.limit, 100, 1, 1000);
  const direction = args.direction === 'backward' ? 'backward' : 'forward';
  const startNs = toNs(args.start, 'start');
  const endNs = toNs(args.end, 'end');
  const startedAt = Date.now();
  const entries = await lokiQuery(startNs, endNs, query, limit, direction);
  const preview = entries.slice(0, 20).map((entry) => isoOf(entry.ns) + ' ' + entry.line.slice(0, 300));
  return [
    'query: ' + query,
    'range: ' + isoOf(startNs) + ' .. ' + isoOf(endNs),
    'returned: ' + entries.length + (entries.length >= limit ? ' (limit reached)' : ''),
    'seconds: ' + Math.round((Date.now() - startedAt) / 100) / 10,
    '',
    preview.join('\n') || '(no entries)',
  ].join('\n');
}

async function checkAccess() {
  const headers = authHeaders();
  const methods = [];
  if (headers.Authorization && headers.Authorization.startsWith('Bearer ')) { methods.push('bearer token'); }
  if (headers.Cookie) { methods.push('cookie'); }
  if (headers.Authorization && headers.Authorization.startsWith('Basic ')) { methods.push('basic auth'); }
  if (methods.length === 0) {
    throw new Error('No Grafana credential configured. Set GRAFANA_TOKEN / GRAFANA_TOKEN_FILE (service-account token) or GRAFANA_COOKIE / GRAFANA_COOKIE_FILE.');
  }
  const now = BigInt(Date.now()) * 1000000n;
  const entries = await lokiQuery(now - 60000000000n, now, DEFAULT_QUERY, 1, 'backward');
  return 'auth: ' + methods.join(', ') + '\naccess: ok\nsample_entries: ' + entries.length;
}

const TOOLS = {
  download_logs: {
    description: 'Download Loki logs for the full range by splitting the interval whenever a request hits the line limit. Writes NDJSON plus a manifest. Use it when Grafana says the line limit was reached.',
    inputSchema: {
      type: 'object',
      properties: {
        start: { type: 'string', description: 'RFC3339 or epoch seconds/milliseconds/nanoseconds.' },
        end: { type: 'string', description: 'RFC3339 or epoch seconds/milliseconds/nanoseconds.' },
        query: { type: 'string', description: 'LogQL query, default {namespace="allure"}.' },
        limit: { type: 'integer', description: 'Lines per request, default 5000, max 5000.' },
        direction: { type: 'string', description: 'forward (default) or backward.' },
        out_dir: { type: 'string', description: 'Subdirectory inside the log root.' },
        max_chunks: { type: 'integer', description: 'Safety cap, default 256.' },
        max_lines: { type: 'integer', description: 'Safety cap, default 2,000,000.' },
      },
      required: ['start', 'end'],
    },
    run: downloadLogs,
  },
  query_logs: {
    description: 'Query a short Loki range and return a preview without writing a file. Useful for checking auth and the query.',
    inputSchema: {
      type: 'object',
      properties: {
        start: { type: 'string' },
        end: { type: 'string' },
        query: { type: 'string' },
        limit: { type: 'integer', description: 'Default 100, max 1000.' },
        direction: { type: 'string' },
      },
      required: ['start', 'end'],
    },
    run: queryLogs,
  },
  check_access: {
    description: 'Check the configured Grafana credential by querying the last minute of logs.',
    inputSchema: { type: 'object', properties: {} },
    run: checkAccess,
  },
};

function send(message) {
  process.stdout.write(JSON.stringify(message) + '\n');
}

function fail(id, message) {
  send({ jsonrpc: '2.0', id, result: { content: [{ type: 'text', text: 'Error: ' + message }], isError: true } });
}

function ok(id, text) {
  send({ jsonrpc: '2.0', id, result: { content: [{ type: 'text', text }], isError: false } });
}

async function handle(message) {
  const id = message.id;
  const method = message.method;

  if (method === 'initialize') {
    send({
      jsonrpc: '2.0',
      id,
      result: {
        protocolVersion: '2025-06-18',
        capabilities: { tools: { listChanged: false } },
        serverInfo: { name: 'ai-agent-grafana-logs', version: '1.0.0' },
      },
    });
    return;
  }
  if (typeof method === 'string' && method.startsWith('notifications/')) { return; }
  if (method === 'ping') {
    send({ jsonrpc: '2.0', id, result: {} });
    return;
  }
  if (method === 'tools/list') {
    send({
      jsonrpc: '2.0',
      id,
      result: {
        tools: Object.keys(TOOLS).map((name) => ({
          name,
          description: TOOLS[name].description,
          inputSchema: TOOLS[name].inputSchema,
        })),
      },
    });
    return;
  }
  if (method === 'tools/call') {
    const params = message.params || {};
    const name = String(params.name || '');
    const args = params.arguments && typeof params.arguments === 'object' ? params.arguments : {};
    const tool = TOOLS[name];
    if (!tool) { fail(id, 'unknown tool ' + name); return; }
    try {
      const text = await tool.run(args);
      ok(id, String(text));
    } catch (error) {
      fail(id, error && error.message ? error.message : String(error));
    }
    return;
  }
  send({ jsonrpc: '2.0', id, error: { code: -32601, message: 'Method not found: ' + method } });
}

// Process requests in order, even if a tool takes many seconds.
let queue = Promise.resolve();
const rl = readline.createInterface({ input: process.stdin, crlfDelay: Infinity });
rl.on('line', (line) => {
  const text = line.trim();
  if (text === '') { return; }
  let message;
  try {
    message = JSON.parse(text);
  } catch (e) {
    send({ jsonrpc: '2.0', id: null, error: { code: -32700, message: 'Parse error' } });
    return;
  }
  queue = queue.then(() => handle(message)).catch((error) => {
    if (message && message.id !== undefined && message.id !== null) {
      fail(message.id, error && error.message ? error.message : String(error));
    }
  });
});

process.stderr.write('grafana-logs MCP ready: ' + BASE + ' datasource=' + DATASOURCE + ' root=' + LOG_ROOT + '\n');
