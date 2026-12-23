/**
 * CodeSync Multi-Language Code Runner (6 languages)
 * - HTML/CSS   : Sandbox iframe Live Preview (bundles sibling .css/.js from room tree)
 * - JavaScript : Ephemeral Blob Web Worker (3s timeout against infinite loops)
 * - SQL        : SQLite WebAssembly (sql.js) with seeded CodeSync sample DB
 * - Python     : Python 3 WebAssembly (Pyodide) with virtual FS for room .py modules
 * - PHP / C++  : Backend API (POST /api/rooms/{code}/run -> XAMPP PHP sandbox / g++ or Wandbox)
 */
(function (root) {
  'use strict';

  const SQLJS_VERSION = '1.12.0';
  const SQLJS_CDN = `https://cdn.jsdelivr.net/npm/sql.js@${SQLJS_VERSION}/dist`;
  const PYODIDE_CDN = 'https://cdn.jsdelivr.net/pyodide/v0.26.4/full';

  let sqlJsPromise = null;
  let pyodidePromise = null;

  function loadScriptOnce(src) {
    return new Promise((resolve, reject) => {
      const existing = document.querySelector(`script[src="${src}"]`);
      if (existing) {
        if (existing.dataset.loaded === '1') return resolve();
        existing.addEventListener('load', () => resolve());
        existing.addEventListener('error', () => reject(new Error(`Không tải được thư viện: ${src}`)));
        return;
      }
      const s = document.createElement('script');
      s.src = src;
      s.async = true;
      s.onload = () => {
        s.dataset.loaded = '1';
        resolve();
      };
      s.onerror = () => reject(new Error(`Không tải được thư viện: ${src}`));
      document.head.appendChild(s);
    });
  }

  function detectRunnerKind(slug, filename) {
    const ext = (filename || '').split('.').pop().toLowerCase();
    if (ext === 'py') return 'python';
    if (ext === 'js' || ext === 'mjs' || ext === 'cjs') return 'javascript';
    if (ext === 'php' || ext === 'phtml') return 'php';
    if (['cpp', 'cc', 'cxx', 'c', 'h', 'hpp'].includes(ext)) return 'cpp';
    if (ext === 'sql') return 'sql';
    if (['html', 'htm', 'css'].includes(ext)) return 'html';

    const s = String(slug || '').toLowerCase();
    if (s === 'python') return 'python';
    if (s === 'javascript') return 'javascript';
    if (s === 'php') return 'php';
    if (s === 'cpp') return 'cpp';
    if (s === 'sql') return 'sql';
    if (s === 'html' || s === 'html/css') return 'html';
    return 'unknown';
  }

  function normalizePath(p) {
    return String(p || '').replace(/\\/g, '/').replace(/^\/+/, '');
  }

  // 1. HTML/CSS Live Preview (bundles sibling .css and .js files from roomFiles)
  function runHtmlPreview({ code, entryPath, roomFiles }) {
    const start = performance.now();
    const isCss = /\.css$/i.test(entryPath || '');
    let html = isCss
      ? `<!DOCTYPE html><html><head><meta charset="utf-8"><style>${code}</style></head><body><div class="card"><h3>CodeSync CSS Preview</h3><p>Đang xem trước CSS: ${entryPath}</p></div></body></html>`
      : String(code || '');

    if (Array.isArray(roomFiles) && roomFiles.length > 0 && !isCss) {
      const byPath = new Map();
      const byName = new Map();
      roomFiles.forEach((f) => {
        const p = normalizePath(f.path || f.name);
        byPath.set(p.toLowerCase(), f.content || '');
        byName.set(String(f.name || '').toLowerCase(), f.content || '');
      });

      const resolveAsset = (href) => {
        const clean = normalizePath(href.split('?')[0].split('#')[0]).replace(/^\.\//, '');
        if (byPath.has(clean.toLowerCase())) return byPath.get(clean.toLowerCase());
        const base = clean.split('/').pop().toLowerCase();
        if (byName.has(base)) return byName.get(base);
        return null;
      };

      html = html.replace(/<link[^>]+href=["']([^"']+\.css(?:\?[^"']*)?)["'][^>]*>/gi, (match, href) => {
        if (/^https?:\/\//i.test(href)) return match;
        const css = resolveAsset(href);
        return css !== null ? `<style>/* ${href} */\n${css}\n</style>` : match;
      });
      html = html.replace(/<script[^>]+src=["']([^"']+\.js(?:\?[^"']*)?)["'][^>]*>\s*<\/script>/gi, (match, src) => {
        if (/^https?:\/\//i.test(src)) return match;
        const js = resolveAsset(src);
        return js !== null ? `<script>/* ${src} */\n${js}\n<\/script>` : match;
      });
    }

    return {
      ok: true,
      mode: 'html',
      engine: 'HTML/CSS Sandbox Preview',
      html,
      stdout: '',
      stderr: '',
      exit_code: 0,
      time_ms: Math.round(performance.now() - start),
    };
  }

  // 2. JavaScript Web Worker Sandbox (3s timeout)
  function runJavaScript({ code, stdin }) {
    return new Promise((resolve) => {
      const start = performance.now();
      const workerCode = `
        'use strict';
        const logs = [];
        const errs = [];
        const fmt = (args) => args.map((a) => {
          if (typeof a === 'string') return a;
          try { return JSON.stringify(a, null, 2); } catch (_) { return String(a); }
        }).join(' ');
        const console = {
          log: (...a) => logs.push(fmt(a)),
          info: (...a) => logs.push(fmt(a)),
          warn: (...a) => errs.push('[WARN] ' + fmt(a)),
          error: (...a) => errs.push('[ERROR] ' + fmt(a)),
        };
        const __stdinLines = ${JSON.stringify(String(stdin || '').split(/\r?\n/))};
        let __stdinIdx = 0;
        const prompt = () => (__stdinIdx < __stdinLines.length ? __stdinLines[__stdinIdx++] : '');
        self.onmessage = async (ev) => {
          try {
            const AsyncFn = Object.getPrototypeOf(async function(){}).constructor;
            const fn = new AsyncFn('console', 'prompt', ev.data.code);
            const ret = await fn(console, prompt);
            if (ret !== undefined) logs.push(String(ret));
            self.postMessage({ ok: true, stdout: logs.join('\\n'), stderr: errs.join('\\n'), exit_code: 0 });
          } catch (err) {
            errs.push(err && err.stack ? err.stack : String(err));
            self.postMessage({ ok: true, stdout: logs.join('\\n'), stderr: errs.join('\\n'), exit_code: 1 });
          }
        };
      `;

      const blob = new Blob([workerCode], { type: 'application/javascript' });
      const workerUrl = URL.createObjectURL(blob);
      const worker = new Worker(workerUrl);

      let finished = false;
      const timer = setTimeout(() => {
        if (finished) return;
        finished = true;
        worker.terminate();
        URL.revokeObjectURL(workerUrl);
        resolve({
          ok: true,
          mode: 'text',
          engine: 'JS Web Worker Sandbox',
          stdout: '',
          stderr: '⏱ Quá thời gian thực thi (giới hạn 3s — nghi ngờ vòng lặp vô hạn).',
          exit_code: 124,
          time_ms: Math.round(performance.now() - start),
        });
      }, 3000);

      worker.onmessage = (ev) => {
        if (finished) return;
        finished = true;
        clearTimeout(timer);
        worker.terminate();
        URL.revokeObjectURL(workerUrl);
        resolve({
          ...ev.data,
          mode: 'text',
          engine: 'JS Web Worker Sandbox',
          time_ms: Math.round(performance.now() - start),
        });
      };

      worker.onerror = (err) => {
        if (finished) return;
        finished = true;
        clearTimeout(timer);
        worker.terminate();
        URL.revokeObjectURL(workerUrl);
        resolve({
          ok: true,
          mode: 'text',
          engine: 'JS Web Worker Sandbox',
          stdout: '',
          stderr: err.message || 'Lỗi cú pháp JavaScript.',
          exit_code: 1,
          time_ms: Math.round(performance.now() - start),
        });
      };

      worker.postMessage({ code: String(code || '') });
    });
  }

  // 3. SQLite WASM (sql.js) with seeded CodeSync sample tables
  async function ensureSqlJs() {
    if (sqlJsPromise) return sqlJsPromise;
    sqlJsPromise = (async () => {
      await loadScriptOnce(`${SQLJS_CDN}/sql-wasm.js`);
      if (!root.initSqlJs) throw new Error('Không khởi tạo được sql.js');
      return root.initSqlJs({ locateFile: (file) => `${SQLJS_CDN}/${file}` });
    })();
    return sqlJsPromise;
  }

  const SQL_SEED = `
    CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, description TEXT);
    INSERT INTO roles VALUES (1, 'admin', 'Quan tri vien'), (2, 'user', 'Thanh vien');

    CREATE TABLE users (id INTEGER PRIMARY KEY, role_id INTEGER, full_name TEXT, email TEXT, status TEXT);
    INSERT INTO users VALUES
      (1, 1, 'Quản trị viên Hệ thống', 'admin@codesync.uit.edu.vn', 'active'),
      (2, 2, 'Nguyễn Đức Duy', 'duynd@codesync.uit.edu.vn', 'active'),
      (3, 2, 'Đinh Nguyễn Tường Duy', 'duydnt@codesync.uit.edu.vn', 'active'),
      (4, 2, 'Trần Minh Khoa', 'sinhvien@codesync.uit.edu.vn', 'active');

    CREATE TABLE languages (id INTEGER PRIMARY KEY, name TEXT, slug TEXT, file_ext TEXT);
    INSERT INTO languages VALUES
      (1, 'Python', 'python', '.py'),
      (2, 'JavaScript', 'javascript', '.js'),
      (3, 'PHP', 'php', '.php'),
      (4, 'C++', 'cpp', '.cpp'),
      (5, 'SQL', 'sql', '.sql'),
      (6, 'HTML/CSS', 'html', '.html');

    CREATE TABLE rooms (id INTEGER PRIMARY KEY, room_code TEXT, title TEXT, language_id INTEGER, owner_id INTEGER, visibility TEXT, status TEXT);
    INSERT INTO rooms VALUES
      (1, 'lseq-crdt-01', 'Sequence CRDT LSEQ Core (Python)', 1, 2, 'public', 'active'),
      (2, 'php-auth-02', 'Xác thực Session & Cookie (PHP)', 3, 2, 'public', 'active'),
      (3, 'js-ws-03', 'Client WebSocket & CRDT Diff', 2, 3, 'public', 'active'),
      (4, 'sql-3nf-04', 'Truy vấn Thống kê CSDL 3NF', 5, 3, 'public', 'active'),
      (5, 'cpp-algo-05', 'Ôn tập Cấu trúc Dữ liệu', 4, 2, 'private', 'active'),
      (6, 'ui-grid-06', 'Layout Bootstrap 5 Landing', 6, 4, 'public', 'active');

    CREATE TABLE room_members (room_id INTEGER, user_id INTEGER, permission TEXT);
    INSERT INTO room_members VALUES
      (1,2,'owner'),(1,3,'editor'),(1,4,'viewer'),
      (2,2,'owner'),(2,3,'editor'),(3,3,'owner'),(3,2,'editor'),
      (4,3,'owner'),(4,2,'viewer'),(5,2,'owner'),(5,3,'editor'),(6,4,'owner');

    CREATE TABLE snapshots (id INTEGER PRIMARY KEY, room_id INTEGER, created_by INTEGER, version_label TEXT, char_count INTEGER);
    INSERT INTO snapshots VALUES
      (1, 1, 2, 'v1.0 - Khởi tạo', 332),
      (2, 1, 3, 'v1.1 - So sánh atom', 452),
      (3, 2, 2, 'v1.0 - Session Cookie', 325),
      (4, 3, 3, 'v1.0 - WebSocket Client', 202),
      (5, 4, 3, 'v1.0 - Query thống kê', 165);
  `;

  async function runSql({ code }) {
    const start = performance.now();
    try {
      const SQL = await ensureSqlJs();
      const db = new SQL.Database();
      db.run(SQL_SEED);
      const results = db.exec(String(code || ''));
      db.close();
      const tables = results.map((r) => ({ columns: r.columns, values: r.values }));
      return {
        ok: true,
        mode: 'sql',
        engine: 'SQLite WASM (sql.js — DB mẫu CodeSync)',
        tables,
        stdout: tables.length ? '' : 'Thực thi câu lệnh SQL thành công (không có tập kết quả trả về).',
        stderr: '',
        exit_code: 0,
        time_ms: Math.round(performance.now() - start),
      };
    } catch (err) {
      return {
        ok: true,
        mode: 'sql',
        engine: 'SQLite WASM (sql.js)',
        tables: [],
        stdout: '',
        stderr: err && err.message ? err.message : String(err),
        exit_code: 1,
        time_ms: Math.round(performance.now() - start),
      };
    }
  }

  // 4. Python 3 WebAssembly (Pyodide) with virtual FS for room .py modules
  async function ensurePyodide(onStatus) {
    if (pyodidePromise) return pyodidePromise;
    pyodidePromise = (async () => {
      if (onStatus) onStatus('Đang tải Python WebAssembly (Pyodide) lần đầu (~8s)...');
      await loadScriptOnce(`${PYODIDE_CDN}/pyodide.js`);
      if (!root.loadPyodide) throw new Error('Không khởi tạo được Pyodide.');
      return root.loadPyodide({ indexURL: `${PYODIDE_CDN}/` });
    })();
    return pyodidePromise;
  }

  async function runPython({ code, stdin, entryPath, roomFiles, onStatus }) {
    const start = performance.now();
    try {
      const py = await ensurePyodide(onStatus);
      py.runPython(`
import os, sys, shutil
ws = '/workspace'
if os.path.exists(ws):
    shutil.rmtree(ws)
os.makedirs(ws, exist_ok=True)
if ws not in sys.path:
    sys.path.insert(0, ws)
`);

      if (Array.isArray(roomFiles)) {
        for (const f of roomFiles) {
          const rel = normalizePath(f.path || f.name);
          if (!rel || !/\.py$/i.test(rel) || rel.includes('..')) continue;
          const full = `/workspace/${rel}`;
          const parent = full.slice(0, full.lastIndexOf('/'));
          py.FS.mkdirTree(parent);
          py.FS.writeFile(full, String(f.content || ''), { encoding: 'utf8' });
        }
      }

      const normEntry = normalizePath(entryPath || 'main.py');
      const fullEntry = `/workspace/${normEntry}`;
      const entryParent = fullEntry.slice(0, fullEntry.lastIndexOf('/'));
      py.FS.mkdirTree(entryParent);
      py.FS.writeFile(fullEntry, String(code || ''), { encoding: 'utf8' });

      py.globals.set('__codesync_code__', String(code || ''));
      py.globals.set('__codesync_stdin__', String(stdin || ''));
      py.globals.set('__codesync_entry__', fullEntry);
      py.globals.set('__codesync_entry_dir__', entryParent);

      const resProxy = await py.runPythonAsync(`
import io, sys, traceback
_old_out, _old_err, _old_in = sys.stdout, sys.stderr, sys.stdin
_out_buf, _err_buf = io.StringIO(), io.StringIO()
sys.stdout, sys.stderr, sys.stdin = _out_buf, _err_buf, io.StringIO(__codesync_stdin__)
if __codesync_entry_dir__ not in sys.path:
    sys.path.insert(0, __codesync_entry_dir__)
_exit = 0
try:
    _ns = {"__name__": "__main__", "__file__": __codesync_entry__}
    exec(compile(__codesync_code__, __codesync_entry__, "exec"), _ns)
except SystemExit as e:
    _exit = e.code if isinstance(e.code, int) else 0
except Exception:
    _exit = 1
    traceback.print_exc(file=_err_buf)
finally:
    sys.stdout, sys.stderr, sys.stdin = _old_out, _old_err, _old_in
{"stdout": _out_buf.getvalue(), "stderr": _err_buf.getvalue(), "exit_code": _exit}
`);
      const out = resProxy.toJs({ dict_converter: Object.fromEntries });
      resProxy.destroy();

      return {
        ok: true,
        mode: 'text',
        engine: 'Python 3 WASM (Pyodide)',
        stdout: out.stdout || '',
        stderr: out.stderr || '',
        exit_code: Number(out.exit_code || 0),
        time_ms: Math.round(performance.now() - start),
      };
    } catch (err) {
      return {
        ok: true,
        mode: 'text',
        engine: 'Python 3 WASM (Pyodide)',
        stdout: '',
        stderr: err && err.message ? err.message : String(err),
        exit_code: 1,
        time_ms: Math.round(performance.now() - start),
      };
    }
  }

  // 5 & 6. PHP Local Sandbox & C++ (Local g++ / Wandbox API) via Backend
  async function runServerSide({ language, code, stdin, entryPath, apiBase, roomCode, csrfToken }) {
    const resp = await fetch(`${apiBase}/rooms/${encodeURIComponent(roomCode)}/run`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrfToken,
      },
      body: JSON.stringify({
        language,
        code,
        stdin,
        entry_path: entryPath,
      }),
    });
    const data = await resp.json();
    if (!data.ok && data.message) {
      return {
        ok: false,
        mode: 'text',
        engine: data.engine || language.toUpperCase(),
        stdout: '',
        stderr: data.message,
        exit_code: -1,
        time_ms: 0,
      };
    }
    return {
      ok: true,
      mode: 'text',
      engine: data.engine || language.toUpperCase(),
      stdout: data.stdout || '',
      stderr: data.stderr || '',
      exit_code: Number(data.exit_code || 0),
      time_ms: Number(data.time_ms || 0),
    };
  }

  async function run(opts) {
    const kind = detectRunnerKind(opts.slug, opts.entryPath);
    if (kind === 'html') return runHtmlPreview(opts);
    if (kind === 'javascript') return runJavaScript(opts);
    if (kind === 'sql') return runSql(opts);
    if (kind === 'python') return runPython(opts);
    if (kind === 'php' || kind === 'cpp') {
      return runServerSide({ ...opts, language: kind });
    }
    return {
      ok: false,
      mode: 'text',
      engine: 'Unsupported',
      stdout: '',
      stderr: `Chưa hỗ trợ chạy trực tiếp cho định dạng tệp: ${opts.entryPath || opts.slug}`,
      exit_code: -1,
      time_ms: 0,
    };
  }

  root.CodeSyncRunner = { run, detectRunnerKind };
})(window);
