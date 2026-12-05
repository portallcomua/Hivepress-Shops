(function () {
  'use strict';

  function parseJsonSafe(text) {
    if (!text) return null;
    try {
      return JSON.parse(text);
    } catch (e) {
      var idx = text.indexOf('{');
      if (idx > 0) {
        try {
          return JSON.parse(text.slice(idx));
        } catch (e2) {
          return null;
        }
      }
      return null;
    }
  }

  function esc(str) {
    return String(str == null ? '' : str).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function init() {
    var cfg = window.HPS_CSV || {};
    var root = document.getElementById('hps-csv-root');

    // Directory table/cards view & search + account tabs work even if CSV block is absent.
    initTabsAndDirectory();

    if (!root || !cfg.ajax || !cfg.nonce) return;

    var texts = cfg.texts || {};
    var fileEl = document.getElementById('hps-csv-file');
    var analyzeBtn = document.getElementById('hps-csv-analyze');
    var mapWrap = document.getElementById('hps-csv-map-wrap');
    var mapBody = document.getElementById('hps-csv-map-body');
    var mapSummary = document.getElementById('hps-csv-summary');
    var autoMatchBtn = document.getElementById('hps-csv-automatch');
    var importBtn = document.getElementById('hps-csv-import');
    var stopImportBtn = document.getElementById('hps-csv-import-stop');
    var progWrap = document.getElementById('hps-csv-prog-wrap');
    var progBar = document.getElementById('hps-csv-prog-bar');
    var progText = document.getElementById('hps-csv-prog-text');
    var msgBox = document.getElementById('hps-csv-msg');
    var missingWrap = document.getElementById('hps-csv-missing-wrap');
    var missingChk = document.getElementById('hps-csv-create-missing');
    var modeRadios = root.querySelectorAll('input[name="hps_csv_mode"]');
    var expBtns = root.querySelectorAll('.hps-csv-export-btn');
    var expProgWrap = document.getElementById('hps-exp-prog-wrap');
    var expProgBar = document.getElementById('hps-exp-prog-bar');
    var expProgText = document.getElementById('hps-exp-prog-text');
    var expStopBtn = document.getElementById('hps-exp-stop');

    var state = {
      fileName: '',
      delim: ';',
      headers: [],
      dataRows: [],
      mapping: []
    };
    var importAbort = false;
    var exportAbort = false;
    var STORAGE_KEY = 'hps_csv_colmap_v1';

    function say(html, type) {
      if (!msgBox) return;
      if (!html) {
        msgBox.style.display = 'none';
        msgBox.className = 'hps-notice';
        msgBox.innerHTML = '';
        return;
      }
      msgBox.className = 'hps-notice ' + (type === 'error' ? 'hps-error' : (type === 'warn' ? 'hps-warn' : 'hps-success'));
      msgBox.innerHTML = html;
      msgBox.style.display = 'block';
    }

    function getMode() {
      var checked = root.querySelector('input[name="hps_csv_mode"]:checked');
      return checked ? checked.value : 'create';
    }

    function syncModeUi() {
      if (missingWrap) {
        missingWrap.style.display = getMode() === 'create' ? 'none' : 'block';
      }
    }

    Array.prototype.forEach.call(modeRadios, function (el) {
      el.addEventListener('change', syncModeUi);
    });
    syncModeUi();

    function loadSavedMap() {
      try {
        var raw = localStorage.getItem(STORAGE_KEY);
        return raw ? JSON.parse(raw) : {};
      } catch (e) {
        return {};
      }
    }

    function saveMapEntry(normH, key) {
      try {
        var m = loadSavedMap();
        if (key) m[normH] = key;
        else delete m[normH];
        localStorage.setItem(STORAGE_KEY, JSON.stringify(m));
      } catch (e) {}
    }

    function normHeader(s) {
      var str = String(s == null ? '' : s).replace(/^\uFEFF/, '').toLowerCase();
      str = str.replace(/[_\-.]+/g, ' ');
      try {
        str = str.replace(/[^\p{L}\p{N}\s]/gu, ' ');
      } catch (e) {
        str = str.replace(/[^\wа-яіїєґА-ЯІЇЄҐ\s]/g, ' ');
      }
      return str.replace(/\s+/g, ' ').trim();
    }

    function stripAttrPrefix(n) {
      return n.replace(/^(атрибут|attribute|attr|поле|field)\s+/i, '').trim();
    }

    function autoMatchHeader(headerText) {
      var targets = cfg.targets || [];
      var n = normHeader(headerText);
      if (!n) return '';
      var nStripped = stripAttrPrefix(n);
      var saved = loadSavedMap();
      if (saved[n] && targets.some(function (t) { return t.key === saved[n]; })) {
        return saved[n];
      }
      for (var i = 0; i < targets.length; i++) {
        var t = targets[i];
        if (normHeader(t.key) === n || normHeader(t.label) === n) return t.key;
        var al = t.aliases || [];
        for (var j = 0; j < al.length; j++) {
          if (normHeader(al[j]) === n) return t.key;
        }
      }
      if (nStripped) {
        for (var i2 = 0; i2 < targets.length; i2++) {
          var t2 = targets[i2];
          if (stripAttrPrefix(normHeader(t2.label)) === nStripped) return t2.key;
          var al2 = t2.aliases || [];
          for (var j2 = 0; j2 < al2.length; j2++) {
            if (stripAttrPrefix(normHeader(al2[j2])) === nStripped) return t2.key;
          }
        }
      }
      return '';
    }

    function decodeBytes(buf) {
      try {
        return new TextDecoder('utf-8', { fatal: true }).decode(buf);
      } catch (e) {
        try {
          return new TextDecoder('windows-1251').decode(buf);
        } catch (e2) {
          return new TextDecoder('utf-8').decode(buf);
        }
      }
    }

    function detectDelimiter(text) {
      var inQ = false;
      var semi = 0;
      var comma = 0;
      for (var i = 0; i < text.length; i++) {
        var ch = text[i];
        if (ch === '"') inQ = !inQ;
        else if (!inQ && (ch === '\n' || ch === '\r')) break;
        else if (!inQ) {
          if (ch === ';') semi++;
          else if (ch === ',') comma++;
        }
      }
      return semi >= comma ? ';' : ',';
    }

    function parseMatrix(text, delim) {
      var s = String(text || '').replace(/^\uFEFF/, '');
      var rows = [];
      var row = [];
      var field = '';
      var inQ = false;
      for (var i = 0; i < s.length; i++) {
        var ch = s[i];
        if (inQ) {
          if (ch === '"') {
            if (s[i + 1] === '"') {
              field += '"';
              i++;
            } else {
              inQ = false;
            }
          } else {
            field += ch;
          }
        } else if (ch === '"') {
          inQ = true;
        } else if (ch === delim) {
          row.push(field);
          field = '';
        } else if (ch === '\r') {
          if (s[i + 1] === '\n') i++;
          row.push(field);
          rows.push(row);
          row = [];
          field = '';
        } else if (ch === '\n') {
          row.push(field);
          rows.push(row);
          row = [];
          field = '';
        } else {
          field += ch;
        }
      }
      if (field.length > 0 || row.length > 0) {
        row.push(field);
        rows.push(row);
      }
      return rows.filter(function (r) {
        return r.length > 1 || (r.length === 1 && String(r[0]).trim() !== '');
      });
    }

    function postForm(fd) {
      return fetch(cfg.ajax, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        body: fd
      }).then(function (res) {
        return res.text().then(function (txt) {
          var parsed = parseJsonSafe(txt);
          if (!parsed) {
            throw new Error(texts.serverErr || 'Server response error');
          }
          return parsed;
        });
      });
    }

    function updateSummary() {
      if (!mapSummary) return;
      var mapped = state.mapping.filter(function (k) { return !!k; }).length;
      mapSummary.textContent =
        state.fileName +
        ' · ' + state.dataRows.length + ' ' + (texts.rowsLbl || 'rows') +
        ' · ' + mapped + '/' + state.headers.length + ' ' + (texts.mappedLbl || 'mapped') +
        ' («' + state.delim + '»)';
    }

    function renderMappingTable() {
      if (!mapBody || !mapWrap) return;
      mapBody.innerHTML = '';
      var targets = cfg.targets || [];

      state.headers.forEach(function (h, idx) {
        var tr = document.createElement('tr');
        var sample = '';
        for (var r = 0; r < Math.min(5, state.dataRows.length); r++) {
          var cand = String((state.dataRows[r] && state.dataRows[r][idx]) || '').trim();
          if (cand) { sample = cand; break; }
        }

        var tdCol = document.createElement('td');
        tdCol.innerHTML = '<strong>' + esc(h || ('#' + (idx + 1))) + '</strong>';

        var tdSample = document.createElement('td');
        tdSample.className = 'hps-muted';
        tdSample.textContent = sample ? (sample.length > 60 ? sample.slice(0, 57) + '...' : sample) : '—';

        var tdSel = document.createElement('td');
        var sel = document.createElement('select');
        var optSkip = document.createElement('option');
        optSkip.value = '';
        optSkip.textContent = texts.skipCol || '— Skip column —';
        sel.appendChild(optSkip);

        targets.forEach(function (t) {
          var opt = document.createElement('option');
          opt.value = t.key;
          opt.textContent = t.label;
          sel.appendChild(opt);
        });
        sel.value = state.mapping[idx] || '';

        var tdStatus = document.createElement('td');
        function paintStatus() {
          if (state.mapping[idx]) {
            tdStatus.innerHTML = '<span class="hps-badge hps-badge--ok">' + esc(texts.matched || 'Matched') + '</span>';
          } else {
            tdStatus.innerHTML = '<span class="hps-badge hps-badge--skip">' + esc(texts.skipped || 'Skipped') + '</span>';
          }
        }
        paintStatus();

        sel.addEventListener('change', function () {
          state.mapping[idx] = sel.value;
          saveMapEntry(normHeader(h), sel.value);
          paintStatus();
          updateSummary();
        });

        tdSel.appendChild(sel);
        tr.appendChild(tdCol);
        tr.appendChild(tdSample);
        tr.appendChild(tdSel);
        tr.appendChild(tdStatus);
        mapBody.appendChild(tr);
      });

      updateSummary();
      mapWrap.style.display = 'block';
    }

    function analyzeFile() {
      var f = fileEl && fileEl.files ? fileEl.files[0] : null;
      if (!f) {
        if (mapWrap) mapWrap.style.display = 'none';
        state = { fileName: '', delim: ';', headers: [], dataRows: [], mapping: [] };
        return Promise.resolve(false);
      }
      return f.arrayBuffer().then(function (buf) {
        var text = decodeBytes(buf);
        var delim = detectDelimiter(text);
        var matrix = parseMatrix(text, delim);
        if (!matrix.length || matrix.length < 2) {
          say(esc(texts.noRows || 'CSV file has no data rows.'), 'error');
          if (mapWrap) mapWrap.style.display = 'none';
          return false;
        }
        state.fileName = f.name;
        state.delim = delim;
        state.headers = matrix[0];
        state.dataRows = matrix.slice(1);
        state.mapping = state.headers.map(autoMatchHeader);
        if (analyzeBtn) analyzeBtn.style.display = 'inline-block';
        if (progWrap) progWrap.style.display = 'none';
        if (progBar) {
          progBar.style.width = '0%';
          progBar.classList.remove('is-done');
        }
        if (progText) progText.textContent = '';
        say('', '');
        renderMappingTable();
        return true;
      });
    }

    if (fileEl) {
      fileEl.addEventListener('change', function () { analyzeFile(); });
    }
    if (analyzeBtn) {
      analyzeBtn.addEventListener('click', function () { analyzeFile(); });
    }
    if (autoMatchBtn) {
      autoMatchBtn.addEventListener('click', function () {
        if (!state.headers.length) return;
        state.mapping = state.headers.map(autoMatchHeader);
        renderMappingTable();
      });
    }
    if (stopImportBtn) {
      stopImportBtn.addEventListener('click', function () {
        importAbort = true;
        stopImportBtn.disabled = true;
      });
    }

    function setImportProgress(done, total, stats, isDone) {
      if (!progWrap || !progBar || !progText) return;
      progWrap.style.display = 'block';
      var pct = isDone ? 100 : (total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0);
      progBar.style.width = pct + '%';
      if (isDone) progBar.classList.add('is-done');
      else progBar.classList.remove('is-done');
      progText.textContent =
        pct + '% · ' + done + ' / ' + total +
        ' (' + (texts.createdLbl || 'created') + ': ' + stats.created +
        ', ' + (texts.updatedLbl || 'updated') + ': ' + stats.updated +
        ', ' + (texts.failedLbl || 'errors') + ': ' + stats.failed + ')';
    }

    if (importBtn) {
      importBtn.addEventListener('click', async function () {
        if (!state.dataRows.length) {
          var ok = await analyzeFile();
          if (!ok) {
            say(esc(texts.chooseFile || 'Choose a CSV file first.'), 'error');
            return;
          }
        }
        var hasTitle = state.mapping.indexOf('title') !== -1;
        var hasId = state.mapping.indexOf('__id') !== -1;
        var hasSku = state.mapping.some(function (k) { return k && k.indexOf('sku') !== -1; });
        var mode = getMode();

        if (!hasTitle && !(mode === 'id' && hasId) && !(mode === 'sku' && hasSku)) {
          say(esc(texts.needTitle || 'Map the "Title" column before importing.'), 'error');
          return;
        }

        importAbort = false;
        importBtn.disabled = true;
        if (stopImportBtn) {
          stopImportBtn.style.display = 'inline-block';
          stopImportBtn.disabled = false;
        }
        say('', '');

        var total = state.dataRows.length;
        var batchSize = 8;
        var createMissing = missingChk ? (missingChk.checked ? '1' : '0') : '1';
        var stats = { created: 0, updated: 0, skipped: 0, failed: 0, warnings: [], errors: [] };
        setImportProgress(0, total, stats, false);

        try {
          var idx = 0;
          while (idx < total && !importAbort) {
            var curBatch = batchSize;
            var sent = false;
            while (!sent && !importAbort) {
              var slice = state.dataRows.slice(idx, idx + curBatch);
              var payload = [];
              for (var r = 0; r < slice.length; r++) {
                var raw = slice[r];
                var obj = {};
                for (var c = 0; c < state.mapping.length; c++) {
                  var key = state.mapping[c];
                  if (!key) continue;
                  var val = raw[c] != null ? String(raw[c]).trim() : '';
                  if (val !== '') {
                    obj[key] = (key === '__images' && obj[key]) ? (obj[key] + ',' + val) : val;
                  }
                }
                payload.push(obj);
              }

              var fd = new FormData();
              fd.append('action', 'hps_csv_import_batch');
              fd.append('nonce', cfg.nonce);
              fd.append('mode', mode);
              fd.append('create_missing', createMissing);
              fd.append('row_offset', String(idx));
              fd.append('rows', JSON.stringify(payload));

              try {
                var res = await postForm(fd);
                if (!res || !res.success) {
                  throw new Error(res && res.data ? String(res.data) : 'Error');
                }
                var d = res.data || {};
                stats.created += Number(d.created || 0);
                stats.updated += Number(d.updated || 0);
                stats.skipped += Number(d.skipped || 0);
                stats.failed += Number(d.failed || 0);
                if (Array.isArray(d.warnings)) {
                  d.warnings.forEach(function (w) { if (stats.warnings.length < 25) stats.warnings.push(w); });
                }
                if (Array.isArray(d.errors)) {
                  d.errors.forEach(function (er) { if (stats.errors.length < 25) stats.errors.push(er); });
                }
                idx += slice.length;
                setImportProgress(idx, total, stats, idx >= total);
                sent = true;
              } catch (batchErr) {
                if (curBatch > 2) {
                  curBatch = Math.max(2, Math.floor(curBatch / 2));
                  batchSize = curBatch;
                } else {
                  throw batchErr;
                }
              }
            }
          }

          var html = '<strong>' + esc(importAbort ? (texts.stopped || 'Stopped') : (texts.done || 'Import completed')) + ':</strong> ' +
            stats.created + ' ' + esc(texts.createdLbl || 'created') + ', ' +
            stats.updated + ' ' + esc(texts.updatedLbl || 'updated') + ', ' +
            stats.skipped + ' ' + esc(texts.skippedLbl || 'skipped') + ', ' +
            stats.failed + ' ' + esc(texts.failedLbl || 'errors') + '.';
          if (stats.warnings.length) {
            html += '<br><strong>' + esc(texts.warningsLbl || 'Warnings') + ':</strong><br>' + stats.warnings.map(esc).join('<br>');
          }
          if (stats.errors.length) {
            html += '<br><strong>' + esc(texts.errorsLbl || 'Errors') + ':</strong><br>' + stats.errors.map(esc).join('<br>');
          }
          say(html, stats.failed > 0 ? 'error' : (stats.warnings.length ? 'warn' : 'success'));
        } catch (err) {
          say(esc(err && err.message ? err.message : (texts.serverErr || 'Error')), 'error');
        }

        importBtn.disabled = false;
        if (stopImportBtn) stopImportBtn.style.display = 'none';
      });
    }

    function csvCell(val, delim) {
      var s = String(val == null ? '' : val);
      if (s.indexOf('"') !== -1 || s.indexOf(delim) !== -1 || s.indexOf('\n') !== -1 || s.indexOf('\r') !== -1) {
        return '"' + s.replace(/"/g, '""') + '"';
      }
      return s;
    }

    if (expStopBtn) {
      expStopBtn.addEventListener('click', function () {
        exportAbort = true;
        expStopBtn.disabled = true;
      });
    }

    Array.prototype.forEach.call(expBtns, function (btn) {
      btn.addEventListener('click', async function () {
        var sep = btn.getAttribute('data-sep') || ';';
        exportAbort = false;
        Array.prototype.forEach.call(expBtns, function (b) { b.disabled = true; });
        if (expStopBtn) { expStopBtn.style.display = 'inline-block'; expStopBtn.disabled = false; }
        if (expProgWrap) expProgWrap.style.display = 'block';
        if (expProgBar) { expProgBar.style.width = '0%'; expProgBar.classList.remove('is-done'); }
        if (expProgText) expProgText.textContent = texts.exporting || 'Exporting...';
        say('', '');

        var lines = [];
        var offset = 0;
        var limit = 200;
        var total = 0;

        try {
          while (!exportAbort) {
            var fd = new FormData();
            fd.append('action', 'hps_csv_export_batch');
            fd.append('nonce', cfg.nonce);
            fd.append('offset', String(offset));
            fd.append('limit', String(limit));

            var res = await postForm(fd);
            if (!res || !res.success) {
              throw new Error(res && res.data ? String(res.data) : 'Error');
            }
            var d = res.data || {};
            if (offset === 0 && Array.isArray(d.headers) && d.headers.length) {
              lines.push(d.headers.map(function (c) { return csvCell(c, sep); }).join(sep));
            }
            total = Number(d.total || 0);
            var rows = Array.isArray(d.rows) ? d.rows : [];
            for (var i = 0; i < rows.length; i++) {
              lines.push(rows[i].map(function (c) { return csvCell(c, sep); }).join(sep));
            }
            offset = Number(d.next_offset || (offset + rows.length));
            var pct = total > 0 ? Math.min(100, Math.round((offset / total) * 100)) : 100;
            if (expProgBar) {
              expProgBar.style.width = pct + '%';
              if (!d.has_more) expProgBar.classList.add('is-done');
            }
            if (expProgText) {
              expProgText.textContent = pct + '% · ' + offset + ' / ' + total;
            }
            if (!d.has_more || !rows.length) break;
          }

          if (!exportAbort) {
            var content = '\uFEFF' + lines.join('\r\n');
            var blob = new Blob([content], { type: 'text/csv;charset=utf-8;' });
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            a.download = 'shop-listings-' + new Date().toISOString().slice(0, 10) + '.csv';
            document.body.appendChild(a);
            a.click();
            setTimeout(function () { URL.revokeObjectURL(url); a.remove(); }, 1000);
            say(esc(texts.exportDone || 'Export ready:') + ' ' + offset + ' ' + esc(texts.rowsLbl || 'rows'), 'success');
          } else {
            say(esc(texts.stopped || 'Stopped'), 'warn');
          }
        } catch (err) {
          say(esc(err && err.message ? err.message : (texts.serverErr || 'Error')), 'error');
        }

        Array.prototype.forEach.call(expBtns, function (b) { b.disabled = false; });
        if (expStopBtn) expStopBtn.style.display = 'none';
      });
    });
  }

  function initTabsAndDirectory() {
    document.addEventListener('click', function (e) {
      var viewBtn = e.target.closest ? e.target.closest('[data-hps-view]') : null;
      if (viewBtn) {
        var wrap = viewBtn.closest('.hps-wrap');
        if (!wrap) return;
        var mode = viewBtn.getAttribute('data-hps-view');
        var tbl = wrap.querySelector('[data-hps-panel="table"]');
        var crd = wrap.querySelector('[data-hps-panel="cards"]');
        if (tbl && crd) {
          tbl.hidden = (mode === 'cards');
          crd.hidden = (mode !== 'cards');
        }
        return;
      }

      var tabBtn = e.target.closest ? e.target.closest('[data-hps-tab]') : null;
      if (tabBtn) {
        var tabsWrap = tabBtn.closest('.hps-wrap');
        if (!tabsWrap) return;
        var target = tabBtn.getAttribute('data-hps-tab');
        Array.prototype.forEach.call(tabsWrap.querySelectorAll('[data-hps-tab]'), function (b) {
          b.classList.toggle('is-active', b === tabBtn);
        });
        Array.prototype.forEach.call(tabsWrap.querySelectorAll('[data-hps-tabpanel]'), function (p) {
          p.hidden = p.getAttribute('data-hps-tabpanel') !== target;
        });
      }
    });

    document.addEventListener('input', function (e) {
      var search = e.target.closest ? e.target.closest('[data-hps-search]') : null;
      if (!search) return;
      var q = (search.value || '').trim().toLowerCase();
      var wrap = search.closest('.hps-wrap');
      if (!wrap) return;
      Array.prototype.forEach.call(wrap.querySelectorAll('[data-hps-shop-item]'), function (item) {
        var hay = (item.getAttribute('data-hps-shop-item') || '').toLowerCase();
        item.style.display = (!q || hay.indexOf(q) !== -1) ? '' : 'none';
      });
    });
  }

  if (document.readyState !== 'loading') {
    init();
  } else {
    document.addEventListener('DOMContentLoaded', init);
  }
})();
