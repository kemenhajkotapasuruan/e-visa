/**
 * background.js - Service Worker Jembatan antara Siskohat Gen.2 (HTTPS 10.100.88.48)
 * dan Sumber Data Biovisa:
 * 1. Cloud GitHub Pages: https://kemenhajkotapasuruan.github.io/e-visa/ (Berfungsi di semua PC tanpa Laragon & tanpa masalah IP Dinamis!)
 * 2. Server Lokal Laragon: http://localhost/e-visa/api.php (atau IP LAN / Hostname)
 */

const GITHUB_PAGES_BASE = 'https://kemenhajkotapasuruan.github.io/e-visa';
const DEFAULT_LOCAL_API = 'http://localhost/e-visa/api.php';
const DEFAULT_LAN_APIS = [];
const DEFAULT_API_TOKEN = '';
const DEFAULT_LEMBAGA_SLUG = '';
const DEFAULT_GDRIVE_GAS_URL = '';
const DEFAULT_GDRIVE_FOLDER = 'Biovisa_Jamaah_PHU_Pasuruan';

let lastWorkingServerApi = '';
let cachedGDriveDocsByCat = null;
let cachedGDriveDocsTs = 0;

async function getStoredConfig() {
  return new Promise(resolve => {
    chrome.storage.local.get(
      ['evisa_source_mode', 'evisa_api_url', 'evisa_api_token', 'evisa_lembaga_slug', 'evisa_gdrive_gas_url', 'evisa_gdrive_folder', 'gh_cloud_records', 'gh_cloud_images', 'gh_siskohat_done_ids'],
      res => {
        resolve({
          sourceMode: res.evisa_source_mode || 'auto_github', // 'auto_github' | 'github_only' | 'local_only'
          apiUrl: res.evisa_api_url || DEFAULT_LOCAL_API,
          apiToken: res.evisa_api_token || DEFAULT_API_TOKEN,
          lembagaSlug: res.evisa_lembaga_slug || DEFAULT_LEMBAGA_SLUG,
          gdriveGasUrl: res.evisa_gdrive_gas_url || DEFAULT_GDRIVE_GAS_URL,
          gdriveFolder: res.evisa_gdrive_folder || DEFAULT_GDRIVE_FOLDER,
          cloudRecords: Array.isArray(res.gh_cloud_records) ? res.gh_cloud_records : [],
          cloudImages: res.gh_cloud_images || {},
          doneIds: res.gh_siskohat_done_ids || {}
        });
      }
    );
  });
}

function arrayBufferToBase64(buffer) {
  let binary = '';
  const bytes = new Uint8Array(buffer);
  const len = bytes.byteLength;
  for (let i = 0; i < len; i++) {
    binary += String.fromCharCode(bytes[i]);
  }
  return btoa(binary);
}

/**
 * Ambil snapshot database terbaru (_SILAHUT_CLOUD_DB.json) & daftar 7 folder dokumen langsung dari Google Drive
 * agar komputer lain (di luar LAN) tetap 100% real-time sama dengan komputer server lokal!
 */
async function fetchGDriveRealtimeState(cfg) {
  let gasUrl = String(cfg.gdriveGasUrl || '').trim();
  let folderName = String(cfg.gdriveFolder || 'Biovisa_Jamaah_PHU_Pasuruan').trim();

  // Jika belum ada di config ekstensi, coba ambil URL GDrive dari cloud_sync_bundle.json di GitHub Pages
  if (!gasUrl) {
    try {
      const bRes = await fetch(`${GITHUB_PAGES_BASE}/storage/data/cloud_sync_bundle.json?_t=${Date.now()}`);
      if (bRes.ok) {
        const bJson = await bRes.json();
        if (bJson && bJson.settings && bJson.settings.gas_gdrive_webapp_url) {
          gasUrl = String(bJson.settings.gas_gdrive_webapp_url).trim();
          if (bJson.settings.gdrive_folder_name) folderName = String(bJson.settings.gdrive_folder_name).trim();
          chrome.storage.local.set({ evisa_gdrive_gas_url: gasUrl, evisa_gdrive_folder: folderName });
        }
      }
    } catch (e) {}
  }
  if (!gasUrl) return null;

  try {
    const listUrl = gasUrl + (gasUrl.includes('?') ? '&' : '?')
      + 'action=list_gdrive_docs&folder_name=' + encodeURIComponent(folderName) + '&_t=' + Date.now();
    const lRes = await fetch(listUrl);
    if (!lRes.ok) return null;
    const lJson = await lRes.json();
    if (!lJson || !lJson.ok || !lJson.categories) return null;

    const cats = lJson.categories;
    cachedGDriveDocsByCat = cats;
    cachedGDriveDocsTs = Date.now();

    let dbRecords = [];
    const bvFiles = Array.isArray(cats.biovisa) ? cats.biovisa : [];
    const dbEntry = bvFiles.find(f => String(f.filename || '').toUpperCase() === '_SILAHUT_CLOUD_DB.JSON');
    if (dbEntry && dbEntry.file_id) {
      try {
        const dlUrl = gasUrl + (gasUrl.includes('?') ? '&' : '?')
          + 'action=get_gdrive_file&file_id=' + encodeURIComponent(dbEntry.file_id) + '&_t=' + Date.now();
        const dlRes = await fetch(dlUrl);
        if (dlRes.ok) {
          const dlJson = await dlRes.json();
          if (dlJson && dlJson.ok && dlJson.base64) {
            const bin = atob(dlJson.base64);
            const bytes = new Uint8Array(bin.length);
            for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
            const rawTxt = new TextDecoder('utf-8').decode(bytes);
            const parsed = JSON.parse(rawTxt);
            if (parsed && Array.isArray(parsed.records)) {
              dbRecords = parsed.records;
            }
          }
        }
      } catch (e) {}
    }

    return { gasUrl, folderName, categories: cats, dbRecords };
  } catch (e) {
    return null;
  }
}

/**
 * Ambil daftar antrean Biovisa dari Google Drive Real-Time + GitHub Pages
 * digabung dengan hasil sinkronisasi baru di browser (gh_cloud_records)
 */
async function fetchQueueFromGitHubPages() {
  const cfg = await getStoredConfig();
  const { cloudRecords, doneIds } = cfg;
  let staticRecords = [];
  let gdriveRecords = [];
  let gdriveCats = null;

  // Jalankan pengambilan Google Drive Real-Time & GitHub Pages secara paralel agar cepat
  const [gdState, ghRecs] = await Promise.all([
    fetchGDriveRealtimeState(cfg),
    (async () => {
      try {
        const res = await fetch(`${GITHUB_PAGES_BASE}/storage/data/records.json?_t=${Date.now()}`);
        if (res.ok) {
          const json = await res.json();
          return Array.isArray(json) ? json : [];
        }
      } catch (e) {}
      return [];
    })()
  ]);

  staticRecords = ghRecs || [];
  if (gdState) {
    gdriveRecords = Array.isArray(gdState.dbRecords) ? gdState.dbRecords : [];
    gdriveCats = gdState.categories || null;
  }

  // Gabungkan: Prioritas urutan terbaru -> gdriveRecords (Real-Time dari Server), lalu staticRecords (GitHub), lalu cloudRecords
  const byPaspor = new Map();
  for (const r of [...gdriveRecords, ...staticRecords, ...cloudRecords]) {
    const key = (r.paspor || r.id || r.filename || '').toUpperCase();
    if (!key || key === 'TANPAPASPOR' || key.startsWith('_SILAHUT_')) continue;
    const isDone = !!(r.siskohat_uploaded || doneIds[r.id] || doneIds[r.paspor]);
    if (!byPaspor.has(key)) {
      byPaspor.set(key, {
        id: r.id || ('bv_' + r.paspor),
        nama: r.nama || '',
        paspor: r.paspor || '',
        enrollment_id: r.enrollment_id || '',
        filename: r.filename || `${r.nama}_${r.paspor}.jpg`,
        size_kb: r.size_kb || 49.2,
        siskohat_uploaded: isDone,
        seven_docs: r.seven_docs ? JSON.parse(JSON.stringify(r.seven_docs)) : { available_count: 0, total_slots: 7, docs: {} }
      });
    } else {
      const existing = byPaspor.get(key);
      if (isDone) existing.siskohat_uploaded = true;
      if (r.seven_docs && r.seven_docs.docs) {
        if (!existing.seven_docs || !existing.seven_docs.docs) {
          existing.seven_docs = JSON.parse(JSON.stringify(r.seven_docs));
        } else {
          Object.keys(r.seven_docs.docs).forEach(ck => {
            if (r.seven_docs.docs[ck] && r.seven_docs.docs[ck].exists) {
              existing.seven_docs.docs[ck] = {
                ...(existing.seven_docs.docs[ck] || {}),
                ...r.seven_docs.docs[ck],
                exists: true
              };
            }
          });
          existing.seven_docs.available_count = Object.values(existing.seven_docs.docs).filter(d => d && d.exists).length;
        }
      }
    }
  }

  // Lengkapi status 7 dokumen langsung dari isi 7 Sub-Folder Google Drive real-time
  const slotDefs = {
    paspor: 1, endorsement: 2, vaksin: 3, kitas: 4, pendukung: 5, biovisa: 6, foto: 7
  };
  if (gdriveCats) {
    Object.keys(slotDefs).forEach(catKey => {
      const filesInCat = Array.isArray(gdriveCats[catKey]) ? gdriveCats[catKey] : [];
      filesInCat.forEach(gf => {
        const gName = String(gf.filename || '');
        if (!gName || gName.toUpperCase().startsWith('_SILAHUT_')) return;
        const baseUpper = gName.replace(/\.[^.]+$/, '').toUpperCase();
        for (const [pKey, rec] of byPaspor.entries()) {
          if (pKey && baseUpper.includes(pKey)) {
            if (!rec.seven_docs || !rec.seven_docs.docs) {
              rec.seven_docs = { available_count: 0, total_slots: 7, docs: {} };
            }
            const prev = rec.seven_docs.docs[catKey] || {};
            rec.seven_docs.docs[catKey] = {
              ...prev,
              exists: true,
              num: slotDefs[catKey],
              key: catKey,
              filename: gName,
              size_kb: gf.size_kb || prev.size_kb || 48,
              gdrive_file_id: gf.file_id || prev.gdrive_file_id || '',
              gdrive_url: gf.url || prev.gdrive_url || ''
            };
            rec.seven_docs.available_count = Object.values(rec.seven_docs.docs).filter(d => d && d.exists).length;
          }
        }
      });
    });
  }

  const list = Array.from(byPaspor.values());
  return {
    ok: true,
    source_label: gdriveRecords.length > 0
      ? 'Google Drive Cloud (Real-Time)'
      : 'GitHub Cloud (kemenhajkotapasuruan.github.io)',
    count: list.length,
    records: list
  };
}

/**
 * Ambil file JPG (Base64) 7 dokumen dari cache ekstensi, Google Drive (Real-Time), atau GitHub Pages
 */
async function fetchBiovisaFileFromGitHubPages(id, paspor, nama) {
  const cfg = await getStoredConfig();
  const { cloudImages } = cfg;
  const queueRes = await fetchQueueFromGitHubPages();
  const records = queueRes.records || [];

  const matched = records.find(
    r =>
      (id && r.id === id) ||
      (paspor && (r.paspor || '').toUpperCase() === paspor.toUpperCase()) ||
      (nama && (r.nama || '').toUpperCase() === nama.toUpperCase())
  );

  if (!matched) {
    throw new Error('Data jamaah tidak ditemukan di Google Drive maupun GitHub Pages.');
  }

  const gasUrl = String(cfg.gdriveGasUrl || DEFAULT_GDRIVE_GAS_URL || '').trim();
  const filename = matched.filename;
  const sevenDocsMeta = (matched.seven_docs && matched.seven_docs.docs) ? matched.seven_docs.docs : {};
  const slotKeys = ['paspor', 'endorsement', 'vaksin', 'kitas', 'pendukung', 'biovisa', 'foto'];
  const docsPayload = {};
  let availableCount = 0;

  for (const catKey of slotKeys) {
    const meta = sevenDocsMeta[catKey];
    const shouldTryFetch = (catKey === 'biovisa') || (meta && meta.exists);
    if (!shouldTryFetch) {
      docsPayload[catKey] = {
        exists: false,
        blocked: true,
        key: catKey,
        filename: '',
        size_kb: 0,
        base64: ''
      };
      continue;
    }

    const targetFn = (meta && meta.filename) ? meta.filename : filename;
    const cloudKey = catKey === 'biovisa' ? targetFn : (`${catKey}:${targetFn}`);

    // 1. Cek cache ekstensi (cloudImages)
    if (cloudImages[cloudKey] || (catKey === 'biovisa' && cloudImages[targetFn])) {
      let b64 = cloudImages[cloudKey] || cloudImages[targetFn];
      if (b64.includes(',')) b64 = b64.split(',')[1];
      const approxKb = Number(((b64.length * 0.75) / 1024).toFixed(2));
      availableCount++;
      docsPayload[catKey] = {
        exists: true,
        blocked: false,
        key: catKey,
        filename: targetFn,
        size_kb: approxKb,
        base64: b64
      };
      continue;
    }

    // 2. Tarik langsung dari Google Drive Real-Time (paling up-to-date!)
    let fetchedOk = false;
    const gdFileId = (meta && meta.gdrive_file_id) ? String(meta.gdrive_file_id) : '';
    if (gasUrl && gdFileId) {
      try {
        const dlUrl = gasUrl + (gasUrl.includes('?') ? '&' : '?')
          + 'action=get_gdrive_file&file_id=' + encodeURIComponent(gdFileId);
        const dlRes = await fetch(dlUrl);
        if (dlRes.ok) {
          const dlJson = await dlRes.json();
          if (dlJson && dlJson.ok && dlJson.base64) {
            const approxKb = Number(((dlJson.base64.length * 0.75) / 1024).toFixed(2));
            availableCount++;
            docsPayload[catKey] = {
              exists: true,
              blocked: false,
              key: catKey,
              filename: targetFn,
              size_kb: approxKb,
              base64: dlJson.base64
            };
            fetchedOk = true;
          }
        }
      } catch (e) {}
    }
    if (fetchedOk) continue;

    // 3. Fallback ke file statis GitHub Pages
    const folderPath = catKey === 'biovisa' ? 'storage/biovisa' : `storage/dokumen/${catKey}`;
    const fileUrl = `${GITHUB_PAGES_BASE}/${folderPath}/${encodeURIComponent(targetFn)}?_t=${Date.now()}`;
    try {
      const imgRes = await fetch(fileUrl);
      if (imgRes.ok) {
        const buf = await imgRes.arrayBuffer();
        const b64 = arrayBufferToBase64(buf);
        const sizeKb = Number((buf.byteLength / 1024).toFixed(2));
        availableCount++;
        docsPayload[catKey] = {
          exists: true,
          blocked: false,
          key: catKey,
          filename: targetFn,
          size_kb: sizeKb,
          base64: b64
        };
      } else {
        docsPayload[catKey] = { exists: false, blocked: true, key: catKey, filename: '', size_kb: 0, base64: '' };
      }
    } catch (e) {
      docsPayload[catKey] = { exists: false, blocked: true, key: catKey, filename: '', size_kb: 0, base64: '' };
    }
  }

  const bvDoc = docsPayload.biovisa || {};
  return {
    ok: true,
    record: {
      ...matched,
      size_kb: bvDoc.size_kb || matched.size_kb,
      base64: bvDoc.base64 || '',
      available_count: availableCount,
      docs: docsPayload
    }
  };
}

/**
 * Bangun daftar kandidat URL Server Lokal / LAN secara cerdas
 */
function getCandidateServerApis(cfg) {
  const list = [];
  const pushUnique = (u) => {
    const clean = String(u || '').trim();
    if (clean && !list.includes(clean)) list.push(clean);
  };
  if (lastWorkingServerApi) pushUnique(lastWorkingServerApi);
  pushUnique(cfg.apiUrl);
  if (Array.isArray(DEFAULT_LAN_APIS)) {
    DEFAULT_LAN_APIS.forEach(pushUnique);
  }
  pushUnique(DEFAULT_LOCAL_API);
  return list;
}

/**
 * Coba hubungi Server Lokal / Server LAN (mencoba otomatis URL tersimpan & IP LAN server)
 */
async function tryFetchAnyServerApi(queryString, options = {}, timeoutMs = 1800) {
  const cfg = await getStoredConfig();
  const candidates = getCandidateServerApis(cfg);
  for (const baseUrl of candidates) {
    const fullUrl = `${baseUrl}?${queryString}`;
    const data = await tryFetchLocalApi(fullUrl, options, timeoutMs);
    if (data && data.ok) {
      lastWorkingServerApi = baseUrl;
      return { data, baseUrl };
    }
  }
  return null;
}

/**
 * Coba ambil dari Laragon Lokal jika tersedia
 */
async function tryFetchLocalApi(urlWithParams, options = {}, timeoutMs = 1800) {
  const cfg = await getStoredConfig();
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    let finalUrl = urlWithParams;
    if (cfg.lembagaSlug && !finalUrl.includes('lembaga=')) {
      finalUrl += (finalUrl.includes('?') ? '&' : '?') + 'lembaga=' + encodeURIComponent(cfg.lembagaSlug);
    }
    const headers = Object.assign({}, options.headers || {});
    if (cfg.apiToken) {
      headers['X-Evisa-Token'] = cfg.apiToken;
    }
    const res = await fetch(finalUrl, {
      ...options,
      headers,
      credentials: 'include',
      signal: controller.signal
    });
    clearTimeout(timer);
    if (!res.ok) return null;
    return await res.json();
  } catch (e) {
    clearTimeout(timer);
    return null;
  }
}

chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
  (async () => {
    try {
      const cfg = await getStoredConfig();

      if (msg.type === 'FETCH_QUEUE') {
        // Jika mode local_only atau auto, cek Server Lokal / Server LAN dulu (timeout cepat)
        if (cfg.sourceMode !== 'github_only') {
          const hit = await tryFetchAnyServerApi(`action=siskohat_queue&_t=${Date.now()}`, {}, 1800);
          if (hit && hit.data && hit.data.ok) {
            const isLocalhost = /localhost|127\.0\.0\.1/i.test(hit.baseUrl);
            hit.data.source_label = isLocalhost ? 'Laragon Lokal' : 'Server LAN Kantor';
            sendResponse({ ok: true, data: hit.data, activeSource: 'local' });
            return;
          }
        }

        // Gunakan Google Drive Real-Time + GitHub Pages Cloud
        const ghData = await fetchQueueFromGitHubPages();
        sendResponse({ ok: true, data: ghData, activeSource: 'github' });
        return;
      }

      if (msg.type === 'FETCH_BIOVISA_FILE') {
        if (cfg.sourceMode !== 'github_only') {
          const params = new URLSearchParams({
            action: 'siskohat_get_all_docs',
            id: msg.id || '',
            paspor: msg.paspor || '',
            nama: msg.nama || ''
          });
          const hitFile = await tryFetchAnyServerApi(params.toString(), {}, 2800);
          if (hitFile && hitFile.data && hitFile.data.ok && hitFile.data.record) {
            sendResponse({ ok: true, data: hitFile.data, activeSource: 'local' });
            return;
          }
        }

        // Ambil langsung dari Google Drive Real-Time / GitHub Pages
        const ghFile = await fetchBiovisaFileFromGitHubPages(msg.id, msg.paspor, msg.nama);
        sendResponse({ ok: true, data: ghFile, activeSource: 'github' });
        return;
      }

      if (msg.type === 'MARK_SISKOHAT_UPLOADED') {
        const doneIds = cfg.doneIds || {};
        if (msg.id) {
          if (msg.status !== false) doneIds[msg.id] = true;
          else delete doneIds[msg.id];
        }
        chrome.storage.local.set({ gh_siskohat_done_ids: doneIds });

        // Update juga ke Server Lokal / LAN bila aktif
        await tryFetchAnyServerApi(
          'action=mark_siskohat',
          {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: msg.id, status: msg.status !== false })
          },
          1800
        );

        sendResponse({ ok: true, data: { ok: true } });
        return;
      }

      if (msg.type === 'LOG_DOM_DEBUG') {
        await tryFetchLocalApi(
          `${cfg.apiUrl}?action=siskohat_dom_debug`,
          {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(msg.debug || {})
          },
          1200
        );
        sendResponse({ ok: true });
        return;
      }

      if (msg.type === 'LOCAL_SCANNER_BRIDGE') {
        const sAct = msg.scannerAction || 'list_scanners';
        const AGENT_BASE = 'http://127.0.0.1:18575';
        const LOCAL_ONLY_API = 'http://127.0.0.1/e-visa/api.php';
        if (sAct === 'scan_jamaah_doc') {
          // 1. Prioritaskan Agen Scanner Lokal di komputer ini (127.0.0.1:18575)
          const agentScan = await tryFetchLocalApi(
            `${AGENT_BASE}/scan`,
            {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify(msg.payload || {})
            },
            90000
          );
          if (agentScan && (agentScan.ok || agentScan.error)) {
            if (agentScan.ok && agentScan.base64) {
              agentScan.data_url = 'data:image/jpeg;base64,' + agentScan.base64;
            }
            sendResponse({ ok: !!agentScan.ok, data: agentScan });
            return;
          }
          // 2. Fallback HANYA ke localhost (127.0.0.1) komputer ini — JANGAN pernah ke IP Server LAN!
          const scanData = await tryFetchLocalApi(
            `${LOCAL_ONLY_API}?action=scan_jamaah_doc`,
            {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify(msg.payload || {})
            },
            60000
          );
          sendResponse({ ok: !!(scanData && scanData.ok), data: scanData });
          return;
        }
        const agentList = await tryFetchLocalApi(`${AGENT_BASE}/list_scanners?_t=${Date.now()}`, {}, 2200);
        if (agentList && agentList.ok) {
          sendResponse({ ok: true, data: agentList });
          return;
        }
        const listData = await tryFetchLocalApi(`${LOCAL_ONLY_API}?action=list_scanners&_t=${Date.now()}`, {}, 2500);
        sendResponse({ ok: !!(listData && listData.ok), data: listData });
        return;
      }

      sendResponse({ ok: false, error: 'Unknown message type' });
    } catch (err) {
      sendResponse({
        ok: false,
        error: 'Gagal mengambil data Biovisa: ' + err.message
      });
    }
  })();

  return true;
});
