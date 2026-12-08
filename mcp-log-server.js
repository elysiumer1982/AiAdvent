#!/usr/bin/env node
// Read-only MCP server for large log files.
//
// The official @modelcontextprotocol/server-filesystem reads whole files and
// builds head/tail lines in memory, which does not work for multi-gigabyte
// logs. This server streams instead: byte ranges, head/tail line windows and a
// bounded regex grep. Every response is capped so it fits the app's tool-result
// budget, and every path is confined to the one allowed directory.
//
// Protocol: MCP over stdio, one JSON-RPC 2.0 message per line.

'use strict';

const fs = require('fs');
const path = require('path');
const readline = require('readline');
const { StringDecoder } = require('string_decoder');

const ROOT = fs.realpathSync(path.resolve(process.argv[2] || '.'));
const DEFAULT_CHARS = 8000;
const MAX_CHARS = 12000;
const MAX_TAIL_BYTES = 8 * 1024 * 1024;
const WHOLE_FILE_LIMIT = 1024 * 1024;
const CHUNK = 256 * 1024;

function int(value, fallback, min, max) {
  const n = Number(value);
  const v = Number.isFinite(n) ? Math.trunc(n) : fallback;
  return Math.max(min, Math.min(max, v));
}

function cut(text, maxChars) {
  const max = int(maxChars, DEFAULT_CHARS, 200, MAX_CHARS);
  if (text.length <= max) {
    return { text, truncated: false };
  }
  return { text: text.slice(0, max) + '\n[truncated]', truncated: true };
}

function safePath(input) {
  const raw = String(input === undefined || input === null ? '.' : input);
  if (raw.includes('\0')) {
    throw new Error('Invalid path.');
  }
  const candidate = path.resolve(ROOT, raw);
  const rel = path.relative(ROOT, candidate);
  if (rel !== '' && (rel.startsWith('..') || path.isAbsolute(rel))) {
    throw new Error('Access denied - path outside allowed directory: ' + raw);
  }
  let real = candidate;
  try {
    real = fs.realpathSync(candidate);
  } catch (e) {
    // The path may not exist; the operation will report the real error.
  }
  const relReal = path.relative(ROOT, real);
  if (relReal !== '' && (relReal.startsWith('..') || path.isAbsolute(relReal))) {
    throw new Error('Access denied - path outside allowed directory: ' + raw);
  }
  return real;
}

function statOf(file) {
  const st = fs.statSync(file);
  if (!st.isFile()) {
    throw new Error('Not a file: ' + path.relative(ROOT, file));
  }
  return st;
}

function openRead(file) {
  return fs.openSync(file, 'r');
}

function readAt(fd, buffer, offset, position) {
  return fs.readSync(fd, buffer, offset, buffer.length - offset, position);
}

function headLines(file, count, maxChars) {
  const st = statOf(file);
  const fd = openRead(file);
  const decoder = new StringDecoder('utf8');
  const buf = Buffer.alloc(64 * 1024);
  let position = 0;
  let text = '';
  let lines = 0;
  let truncated = false;
  try {
    while (position < st.size) {
      const n = readAt(fd, buf, 0, position);
      if (n <= 0) { break; }
      position += n;
      text += decoder.write(buf.subarray(0, n));
      const parts = text.split('\n');
      lines = parts.length - 1;
      if (lines >= count || text.length > maxChars) {
        truncated = position < st.size;
        break;
      }
    }
    text += decoder.end();
  } finally {
    fs.closeSync(fd);
  }
  const parts = text.split('\n');
  if (parts.length > count) { parts.length = count; }
  const body = parts.join('\n');
  const limited = cut(body, maxChars);
  return (
    'file: ' + path.relative(ROOT, file) + '\n' +
    'total_bytes: ' + st.size + '\n' +
    'returned_lines: ' + parts.length + '\n' +
    'truncated: ' + (limited.truncated || truncated || position < st.size) + '\n\n' +
    limited.text
  );
}

function tailLines(file, count, maxChars) {
  const st = statOf(file);
  if (st.size === 0) {
    return 'file: ' + path.relative(ROOT, file) + '\ntotal_bytes: 0\n\n(empty file)';
  }
  const fd = openRead(file);
  const chunks = [];
  let position = st.size;
  let bytes = 0;
  let newlines = 0;
  const buf = Buffer.alloc(64 * 1024);
  try {
    while (position > 0 && newlines <= count && bytes < MAX_TAIL_BYTES) {
      const size = Math.min(buf.length, position);
      const start = position - size;
      const n = readAt(fd, buf, 0, start);
      if (n <= 0) { break; }
      const chunk = Buffer.from(buf.subarray(0, n));
      chunks.unshift(chunk);
      bytes += n;
      position -= n;
      for (let i = 0; i < chunk.length; i++) {
        if (chunk[i] === 0x0a) { newlines++; }
      }
    }
  } finally {
    fs.closeSync(fd);
  }
  let text = Buffer.concat(chunks).toString('utf8');
  if (text.endsWith('\n')) { text = text.slice(0, -1); }
  let lines = text.split('\n');
  const totalLines = lines.length;
  if (lines.length > count) { lines = lines.slice(-count); }
  // Keep the newest lines that fit the character budget.
  let body = lines.join('\n');
  if (body.length > maxChars) {
    const kept = [];
    let used = 0;
    for (let i = lines.length - 1; i >= 0; i--) {
      const add = lines[i].length + (kept.length ? 1 : 0);
      if (used + add > maxChars) { break; }
      kept.unshift(lines[i]);
      used += add;
    }
    if (kept.length === 0) {
      // One line longer than the whole budget (for example a minified log):
      // return the newest characters, which is what a tail is asked for.
      body = '[...truncated...]\n' + lines[lines.length - 1].slice(-maxChars);
    } else {
      body = '[...truncated...]\n' + kept.join('\n');
    }
  }
  return (
    'file: ' + path.relative(ROOT, file) + '\n' +
    'total_bytes: ' + st.size + '\n' +
    'start_offset: ' + position + '\n' +
    'returned_lines: ' + Math.min(lines.length, totalLines) + '\n' +
    'reached_start_of_file: ' + (position === 0) + '\n\n' +
    body
  );
}

function buildRegex(pattern, ignoreCase) {
  const flags = ignoreCase ? 'i' : '';
  try {
    return new RegExp(pattern, flags);
  } catch (e) {
    return new RegExp(String(pattern).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), flags);
  }
}

const LONG_LINE_CARRY = 1024 * 1024;
const LONG_LINE_OVERLAP = 64 * 1024;

// Shared streaming scanner for grep and count_matches. Long lines are searched
// in segments with an overlap, so every byte is examined once instead of the
// earlier behaviour of keeping only the newest 1 MiB of a long line.
function streamScan(file, regex, options, mode) {
  const st = statOf(file);
  const isGrep = mode === 'grep';
  const maxMatches = int(options.max_matches, 20, 1, 200);
  const maxScan = int(options.max_scan_bytes, 256 * 1024 * 1024, 1024, 1024 * 1024 * 1024);
  const maxSeconds = int(options.max_seconds, 15, 1, 60);
  const maxChars = int(options.max_chars, DEFAULT_CHARS, 200, MAX_CHARS);
  const startOffset = int(options.start_offset, 0, 0, st.size);
  const fd = openRead(file);
  const buf = Buffer.alloc(CHUNK);
  const decoder = new StringDecoder('utf8');
  const g = new RegExp(regex.source, regex.flags + 'g');
  const matches = [];
  const startedAt = Date.now();
  let position = startOffset;
  let scanned = 0;
  let lineNo = 1;
  let linesScanned = 0;
  let linesWithMatches = 0;
  let totalMatches = 0;
  let firstMatchLine = null;
  let lastMatchLine = null;
  let carry = '';
  let currentLineMatched = false;
  let chars = 0;
  let lastMatch = '';
  let stopped = false;
  let timeTruncated = false;
  let longLine = false;

  function scanText(text) {
    if (text === '') { return; }
    g.lastIndex = 0;
    let m;
    while ((m = g.exec(text)) !== null) {
      totalMatches++;
      currentLineMatched = true;
      if (firstMatchLine === null) { firstMatchLine = lineNo; }
      lastMatchLine = lineNo;
      lastMatch = m[0];
      if (isGrep) {
        const index = typeof m.index === 'number' ? m.index : 0;
        const from = Math.max(0, index - 200);
        const to = Math.min(text.length, index + 400);
        let shown = text.slice(from, to);
        if (from > 0) { shown = '...' + shown; }
        if (to < text.length) { shown = shown + '...'; }
        const entry = lineNo + ': ' + shown;
        matches.push(entry);
        chars += entry.length + 1;
        if (matches.length >= maxMatches || chars >= maxChars) {
          stopped = true;
          break;
        }
      }
      if (m[0] === '') { g.lastIndex++; }
    }
  }

  function finishLine() {
    if (currentLineMatched) { linesWithMatches++; }
    linesScanned++;
    lineNo++;
    currentLineMatched = false;
  }

  try {
    while (position < st.size && scanned < maxScan && !stopped) {
      if (Date.now() - startedAt > maxSeconds * 1000) {
        timeTruncated = true;
        break;
      }
      const n = readAt(fd, buf, 0, position);
      if (n <= 0) { break; }
      position += n;
      scanned += n;
      const text = carry + decoder.write(buf.subarray(0, n));
      let start = 0;
      let nl;
      while (!stopped && (nl = text.indexOf('\n', start)) !== -1) {
        scanText(text.slice(start, nl));
        finishLine();
        start = nl + 1;
      }
      carry = text.slice(start);
      if (!stopped && carry.length > LONG_LINE_CARRY) {
        // Search the front, keep the last overlap for a match that crosses the
        // cut. The overlap is searched next time, so no byte is skipped.
        scanText(carry.slice(0, carry.length - LONG_LINE_OVERLAP));
        carry = carry.slice(carry.length - LONG_LINE_OVERLAP);
        longLine = true;
      }
    }
    if (!stopped && carry !== '') {
      scanText(carry);
      finishLine();
    }
  } finally {
    fs.closeSync(fd);
  }

  return {
    st, position, scanned, lineNo, linesScanned, linesWithMatches, totalMatches,
    firstMatchLine, lastMatchLine, lastMatch, matches, stopped, timeTruncated,
    longLine, startOffset,
  };
}

function grepFile(file, pattern, options) {
  const regex = buildRegex(String(pattern || ''), !!options.ignore_case);
  const r = streamScan(file, regex, options, 'grep');
  return (
    'file: ' + path.relative(ROOT, file) + '\n' +
    'total_bytes: ' + r.st.size + '\n' +
    'start_offset: ' + r.startOffset + '\n' +
    'next_offset: ' + r.position + '\n' +
    'scanned_bytes: ' + r.scanned + '\n' +
    'scan_truncated: ' + (r.position < r.st.size) + '\n' +
    'time_truncated: ' + r.timeTruncated + '\n' +
    'matches: ' + r.matches.length + '\n' +
    (r.startOffset > 0 ? 'note: line numbers are relative to start_offset\n' : '') +
    (r.longLine ? 'note: long lines were searched in overlapping segments\n' : '') +
    '\n' + (r.matches.length ? r.matches.join('\n') : '(no matches)')
  );
}

function countMatches(file, pattern, options) {
  const regex = buildRegex(String(pattern || ''), !!options.ignore_case);
  const r = streamScan(file, regex, options, 'count');
  const sample = (r.lastMatch || '').slice(0, 200);
  return (
    'file: ' + path.relative(ROOT, file) + '\n' +
    'total_bytes: ' + r.st.size + '\n' +
    'start_offset: ' + r.startOffset + '\n' +
    'next_offset: ' + r.position + '\n' +
    'scanned_bytes: ' + r.scanned + '\n' +
    'scan_truncated: ' + (r.position < r.st.size) + '\n' +
    'time_truncated: ' + r.timeTruncated + '\n' +
    'lines_scanned: ' + r.linesScanned + '\n' +
    'lines_with_matches: ' + r.linesWithMatches + '\n' +
    'total_matches: ' + r.totalMatches + '\n' +
    'first_match_line: ' + (r.firstMatchLine === null ? 'none' : r.firstMatchLine) + '\n' +
    'last_match_line: ' + (r.lastMatchLine === null ? 'none' : r.lastMatchLine) + '\n' +
    'last_match_sample: ' + JSON.stringify(sample) + '\n' +
    (r.startOffset > 0 ? 'note: line numbers are relative to start_offset\n' : '') +
    (r.longLine ? 'note: long lines were searched in overlapping segments\n' : '')
  );
}


function readRange(file, options) {
  const st = statOf(file);
  const length = int(options.length, 8192, 1, MAX_CHARS);
  let offset = int(options.offset, 0, 0, Math.max(0, st.size));
  if (offset > st.size) { offset = st.size; }
  const size = Math.min(length, Math.max(0, st.size - offset));
  const buf = Buffer.alloc(size);
  const fd = openRead(file);
  let n = 0;
  try {
    n = size > 0 ? readAt(fd, buf, 0, offset) : 0;
  } finally {
    fs.closeSync(fd);
  }
  let startsMidLine = false;
  if (offset > 0) {
    const before = Buffer.alloc(1);
    const fd2 = openRead(file);
    try {
      readAt(fd2, before, 0, offset - 1);
      startsMidLine = before[0] !== 0x0a;
    } finally {
      fs.closeSync(fd2);
    }
  }
  const limited = cut(buf.subarray(0, n).toString('utf8'), MAX_CHARS);
  const suffix = '\n[truncated]';
  const bodyText = limited.truncated && limited.text.endsWith(suffix)
    ? limited.text.slice(0, -suffix.length)
    : limited.text;
  const next = offset + (limited.truncated ? Buffer.byteLength(bodyText, 'utf8') : n);
  return (
    'file: ' + path.relative(ROOT, file) + '\n' +
    'total_bytes: ' + st.size + '\n' +
    'offset: ' + offset + '\n' +
    'returned_bytes: ' + n + '\n' +
    'next_offset: ' + next + '\n' +
    'eof: ' + (offset + n >= st.size) + '\n' +
    'starts_mid_line: ' + startsMidLine + '\n\n' +
    limited.text
  );
}

function readTextFile(file, options) {
  const st = statOf(file);
  const head = options.head === undefined ? null : int(options.head, 100, 1, 200000);
  const tail = options.tail === undefined ? null : int(options.tail, 100, 1, 200000);
  const maxChars = int(options.max_chars, DEFAULT_CHARS, 200, MAX_CHARS);
  if (head !== null) {
    return headLines(file, head, maxChars);
  }
  if (tail !== null) {
    return tailLines(file, tail, maxChars);
  }
  if (st.size > WHOLE_FILE_LIMIT) {
    throw new Error(
      'File is ' + st.size + ' bytes; refusing to read it whole. Use read_range with ' +
      'offset/length, tail_lines, head_lines, or grep instead.'
    );
  }
  const buf = Buffer.alloc(st.size);
  const fd = openRead(file);
  let n = 0;
  try {
    n = st.size > 0 ? readAt(fd, buf, 0, 0) : 0;
  } finally {
    fs.closeSync(fd);
  }
  return cut(buf.subarray(0, n).toString('utf8'), maxChars).text;
}

function listDirectory(dir, options) {
  const realDir = safePath(dir);
  const limit = int(options.limit, 500, 1, 2000);
  const entries = fs.readdirSync(realDir, { withFileTypes: true });
  entries.sort((a, b) => a.name.localeCompare(b.name));
  const lines = [];
  for (const entry of entries) {
    if (entry.name.startsWith('.')) { continue; }
    const full = path.join(realDir, entry.name);
    let suffix = '';
    if (entry.isFile()) {
      try {
        const st = fs.statSync(full);
        suffix = '\t' + st.size + ' bytes\t' + st.mtime.toISOString();
      } catch (e) {}
      lines.push('[FILE] ' + entry.name + suffix);
    } else if (entry.isDirectory()) {
      lines.push('[DIR]  ' + entry.name);
    }
    if (lines.length >= limit) {
      lines.push('… limit ' + limit + ' reached');
      break;
    }
  }
  return 'directory: ' + (path.relative(ROOT, realDir) || '.') + '\nentries: ' + lines.length +
    '\n\n' + (lines.length ? lines.join('\n') : '(empty)');
}

function getFileInfo(file) {
  const st = fs.statSync(file);
  return [
    'path: ' + path.relative(ROOT, file),
    'type: ' + (st.isDirectory() ? 'directory' : st.isFile() ? 'file' : 'other'),
    'size: ' + st.size + ' bytes',
    'modified: ' + st.mtime.toISOString(),
    'created: ' + st.birthtime.toISOString(),
  ].join('\n');
}

const TOOLS = {
  list_directory: {
    description: 'List files and directories with sizes. Read-only.',
    inputSchema: {
      type: 'object',
      properties: {
        path: { type: 'string', description: 'Directory path, absolute or relative to the allowed root.' },
        limit: { type: 'integer', description: 'Maximum entries (default 500).' },
      },
      required: ['path'],
    },
    run: (a) => listDirectory(a.path || '.', a),
  },
  get_file_info: {
    description: 'Return size and timestamps for one path. Use before reading a large file.',
    inputSchema: {
      type: 'object',
      properties: {
        path: { type: 'string', description: 'File or directory path.' },
      },
      required: ['path'],
    },
    run: (a) => getFileInfo(safePath(a.path)),
  },
  read_text_file: {
    description: 'Read a small text file, or head/tail lines of a larger one. Refuses whole reads over 1 MiB.',
    inputSchema: {
      type: 'object',
      properties: {
        path: { type: 'string' },
        head: { type: 'integer', description: 'First N lines only.' },
        tail: { type: 'integer', description: 'Last N lines only.' },
        max_chars: { type: 'integer', description: 'Output character cap (default 8000, max 12000).' },
      },
      required: ['path'],
    },
    run: (a) => readTextFile(safePath(a.path), a),
  },
  read_range: {
    description: 'Read a bounded byte range of a file. Returns offset, next_offset, eof and total size; use it to page through multi-GB logs.',
    inputSchema: {
      type: 'object',
      properties: {
        path: { type: 'string' },
        offset: { type: 'integer', description: 'Byte offset to start at (default 0).' },
        length: { type: 'integer', description: 'Bytes to return (default 8192, max 12000).' },
      },
      required: ['path'],
    },
    run: (a) => readRange(safePath(a.path), a),
  },
  head_lines: {
    description: 'Stream the first N lines of a file without reading it whole.',
    inputSchema: {
      type: 'object',
      properties: {
        path: { type: 'string' },
        lines: { type: 'integer', description: 'Line count (default 100, max 2000).' },
      },
      required: ['path'],
    },
    run: (a) => headLines(safePath(a.path), int(a.lines, 100, 1, 2000), int(a.max_chars, DEFAULT_CHARS, 200, MAX_CHARS)),
  },
  tail_lines: {
    description: 'Stream the last N lines of a file by seeking from the end. Best first step for recent log errors.',
    inputSchema: {
      type: 'object',
      properties: {
        path: { type: 'string' },
        lines: { type: 'integer', description: 'Line count (default 200, max 2000).' },
      },
      required: ['path'],
    },
    run: (a) => tailLines(safePath(a.path), int(a.lines, 200, 1, 2000), int(a.max_chars, DEFAULT_CHARS, 200, MAX_CHARS)),
  },
  grep: {
    description: 'Stream-search file contents with a regular expression and return a few snippets. For totals use count_matches instead. Reports scanned bytes, next_offset and whether the scan was truncated.',
    inputSchema: {
      type: 'object',
      properties: {
        path: { type: 'string' },
        pattern: { type: 'string', description: 'JavaScript regular expression; falls back to a literal string if invalid.' },
        ignore_case: { type: 'boolean' },
        max_matches: { type: 'integer', description: 'Default 20, max 200.' },
        max_scan_bytes: { type: 'integer', description: 'Default 256 MiB, max 1 GiB.' },
        max_seconds: { type: 'integer', description: 'Wall-clock budget for this scan, default 15, max 60.' },
        start_offset: { type: 'integer', description: 'Byte offset to start scanning at (default 0).' },
      },
      required: ['path', 'pattern'],
    },
    run: (a) => grepFile(safePath(a.path), String(a.pattern || ''), a),
  },
  count_matches: {
    description: 'Count regex matches over a whole file range without returning every hit. Use it for full-file or per-endpoint totals; it reports scanned bytes, truncation, and first/last matching line numbers.',
    inputSchema: {
      type: 'object',
      properties: {
        path: { type: 'string' },
        pattern: { type: 'string', description: 'JavaScript regular expression; falls back to a literal string if invalid.' },
        ignore_case: { type: 'boolean' },
        max_scan_bytes: { type: 'integer', description: 'Default 256 MiB, max 1 GiB.' },
        max_seconds: { type: 'integer', description: 'Wall-clock budget for this scan, default 15, max 60.' },
        start_offset: { type: 'integer', description: 'Byte offset to start scanning at (default 0).' },
      },
      required: ['path', 'pattern'],
    },
    run: (a) => countMatches(safePath(a.path), String(a.pattern || ''), a),
  },
  list_allowed_directories: {
    description: 'Show the only directory this server may read.',
    inputSchema: { type: 'object', properties: {} },
    run: () => 'allowed directory: ' + ROOT,
  },
};

function send(message) {
  process.stdout.write(JSON.stringify(message) + '\n');
}

const serverInfo = { name: 'ai-agent-logs', version: '1.0.0' };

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
  const id = message.id;
  const method = message.method;

  if (method === 'initialize') {
    send({
      jsonrpc: '2.0',
      id,
      result: {
        protocolVersion: '2025-06-18',
        capabilities: { tools: { listChanged: false } },
        serverInfo,
      },
    });
    return;
  }
  if (method === 'notifications/initialized' || String(method).startsWith('notifications/')) {
    return;
  }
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
    if (!tool) {
      send({
        jsonrpc: '2.0',
        id,
        result: { content: [{ type: 'text', text: 'Error: unknown tool ' + name }], isError: true },
      });
      return;
    }
    try {
      const output = tool.run(args);
      send({
        jsonrpc: '2.0',
        id,
        result: { content: [{ type: 'text', text: String(output) }], isError: false },
      });
    } catch (e) {
      send({
        jsonrpc: '2.0',
        id,
        result: { content: [{ type: 'text', text: 'Error: ' + (e && e.message ? e.message : String(e)) }], isError: true },
      });
    }
    return;
  }
  send({ jsonrpc: '2.0', id, error: { code: -32601, message: 'Method not found: ' + method } });
});

process.stderr.write('log MCP server ready, root=' + ROOT + '\n');
