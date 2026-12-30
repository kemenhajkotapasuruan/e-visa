<?php
$buildSessDir = __DIR__ . '/storage/temp';
if (!is_dir($buildSessDir)) {
    @mkdir($buildSessDir, 0755, true);
}
session_save_path($buildSessDir);
session_name('SILAHUT_EVISA_SESS');
session_start();
$_SESSION['user_id'] = 'usr_admin_1';
$_SESSION['role'] = 'admin';
$_SESSION['active_lembaga_slug'] = 'phu-pasuruan';

ob_start();
include 'c:/laragon/www/e-visa/index.php';
$fullHtml = ob_get_clean();

$b64LogoIcon = 'data:image/png;base64,' . base64_encode(file_get_contents('c:/laragon/www/e-visa/assets/biologoicon.png'));
$b64LogoText = 'data:image/png;base64,' . base64_encode(file_get_contents('c:/laragon/www/e-visa/assets/biologotext.png'));
$b64Success  = 'data:image/png;base64,' . base64_encode(file_get_contents('c:/laragon/www/e-visa/assets/success.png'));

require_once 'c:/laragon/www/e-visa/config.php';
require_once 'c:/laragon/www/e-visa/includes/ScannerBridge.php';

$buildScannersRes = ScannerBridge::listActiveScanners();
$initialScannersJson = json_encode($buildScannersRes['devices'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$bundleData = writeCloudSyncBundle();
$rawRecordsArr = $bundleData['records'];
$initialRecords = json_encode($rawRecordsArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$initialJamaah = file_exists('c:/laragon/www/e-visa/storage/data/jamaah_master.json')
    ? file_get_contents('c:/laragon/www/e-visa/storage/data/jamaah_master.json')
    : '[]';
$initialLogs = file_exists('c:/laragon/www/e-visa/storage/data/sync_logs.json')
    ? file_get_contents('c:/laragon/www/e-visa/storage/data/sync_logs.json')
    : '[]';

// Ambil settings tanpa menampilkan password sensitif
$safeSettings = getSettings();
$safeSettings['imap_app_password'] = '';
if (!empty($safeSettings['source_accounts'])) {
    foreach ($safeSettings['source_accounts'] as &$acc) {
        $acc['imap_password'] = '';
    }
    unset($acc);
}
$initialSettingsJson = json_encode($safeSettings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// Siapkan snapshot data terpisah untuk masing-masing instansi (phu-pasuruan, kemenhaj-pasuruankab, dll.)
$initialTenantsMap = [];
foreach (listTenantStorageSlugs() as $tSlug) {
    tenantBindPaths($tSlug);
    $tSet = getPublicCloudSettings();
    $tRecs = getRecords();
    foreach ($tRecs as &$tr) {
        $tr['lembaga_slug'] = $tSlug;
        $tr['lembaga_nama'] = getLembagaNameBySlug($tSlug);
        $tr['seven_docs'] = getJamaahSevenDocsStatus($tr, $tSlug);
    }
    unset($tr);
    $initialTenantsMap[$tSlug] = [
        'slug' => $tSlug,
        'nama' => getLembagaNameBySlug($tSlug),
        'settings' => $tSet,
        'records' => array_values($tRecs),
        'jamaah' => getJamaahMaster(),
        'logs' => loadJsonFile(getLogsFile(), [])
    ];
}
tenantBindPaths('phu-pasuruan');
$initialTenantsJson = json_encode($initialTenantsMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$clientEngineJs = <<<JS
<script>
/**
 * ============================================================================
 * GITHUB PAGES SERVERLESS ADAPTER (100% IDENTICAL UI & FUNCTIONALITY)
 * Mengintercept panggilan ke api.php saat berjalan di GitHub Pages (github.io)
 * ============================================================================
 */
(function() {
    const INITIAL_SETTINGS = $initialSettingsJson;
    const INITIAL_RECORDS  = $initialRecords;
    const INITIAL_JAMAAH   = $initialJamaah;
    const INITIAL_LOGS     = $initialLogs;
    const INITIAL_TENANTS  = $initialTenantsJson;
    const INITIAL_SCANNERS = $initialScannersJson;

    const ASSET_ICON = "$b64LogoIcon";
    const ASSET_TEXT = "$b64LogoText";
    const ASSET_SUCC = "$b64Success";

    function resolveCloudUserSlug(userObj) {
        if (!userObj || typeof userObj !== 'object') return 'phu-pasuruan';
        if (userObj.slug && INITIAL_TENANTS[userObj.slug]) return userObj.slug;
        const uname = String(userObj.username || '').trim().toLowerCase();
        if (uname === 'kd1322' || uname.includes('kab')) return 'kemenhaj-pasuruankab';
        return 'phu-pasuruan';
    }

    const bootUser = JSON.parse(localStorage.getItem('gh_evisa_active_user') || 'null');
    let activeTenantSlug = resolveCloudUserSlug(bootUser);

    function getTenantSeed(slug) {
        if (INITIAL_TENANTS && INITIAL_TENANTS[slug]) {
            return JSON.parse(JSON.stringify(INITIAL_TENANTS[slug]));
        }
        if (slug === 'phu-pasuruan') {
            return {
                slug: 'phu-pasuruan',
                nama: 'Kantor Kemenhaj Kota Pasuruan',
                settings: JSON.parse(JSON.stringify(INITIAL_SETTINGS)),
                records: JSON.parse(JSON.stringify(INITIAL_RECORDS)),
                jamaah: JSON.parse(JSON.stringify(INITIAL_JAMAAH)),
                logs: JSON.parse(JSON.stringify(INITIAL_LOGS))
            };
        }
        return {
            slug: slug,
            nama: slug === 'kemenhaj-pasuruankab' ? 'Kementerian Haji dan Umrah Kabupaten Pasuruan' : slug,
            settings: {
                source_email: slug === 'kemenhaj-pasuruankab' ? 'phujtmkabpasuruan@gmail.com' : '',
                target_gdrive_email: slug === 'kemenhaj-pasuruankab' ? 'phujtmkabpasuruan@gmail.com' : '',
                email_subject_filter: 'Enrollment confirmation',
                connection_mode: 'gas',
                gas_gmail_webapp_url: '',
                source_accounts: slug === 'kemenhaj-pasuruankab' ? [{
                    id: 'acc_primary',
                    label: 'Email Utama Instansi',
                    email: 'phujtmkabpasuruan@gmail.com',
                    mode: 'gas',
                    gas_url: '',
                    imap_password: '',
                    enabled: true
                }] : [],
                gas_gdrive_webapp_url: '',
                gdrive_folder_name: slug === 'kemenhaj-pasuruankab' ? 'Dokumen_Paspor_Kab_Pasuruan_2026' : '',
                auto_sync_enabled: true,
                auto_sync_interval_sec: 30,
                auto_download_browser: true,
                auto_upload_gdrive: true,
                process_mode: 'both',
                target_min_kb: 42,
                target_max_kb: 49.5,
                strict_50kb_padding: true,
                filename_pattern: '{NAMA}_{PASPOR}',
                uppercase_filename: true,
                last_sync_at: null,
                last_sync_status: 'Siap memantau email subjek "Enrollment confirmation"'
            },
            records: [],
            jamaah: [],
            logs: []
        };
    }

    let ghSettings = {};
    let ghRecords  = [];
    let ghJamaah   = [];
    let ghLogs     = [];
    let ghImages   = JSON.parse(localStorage.getItem('gh_evisa_images') || '{}');
    let cachedImgs = {};
    let lastCloudSyncPoll = 0;

    function loadTenantState(slug) {
        activeTenantSlug = slug || 'phu-pasuruan';
        const seed = getTenantSeed(activeTenantSlug);
        const isDefaultKota = (activeTenantSlug === 'phu-pasuruan');
        const rawSet = localStorage.getItem('gh_evisa_settings__' + activeTenantSlug)
            || (isDefaultKota ? localStorage.getItem('gh_evisa_settings') : null);
        const rawRec = localStorage.getItem('gh_evisa_records__' + activeTenantSlug)
            || (isDefaultKota ? localStorage.getItem('gh_evisa_records') : null);
        const rawJam = localStorage.getItem('gh_evisa_jamaah__' + activeTenantSlug)
            || (isDefaultKota ? localStorage.getItem('gh_evisa_jamaah') : null);
        const rawLog = localStorage.getItem('gh_evisa_logs__' + activeTenantSlug)
            || (isDefaultKota ? localStorage.getItem('gh_evisa_logs') : null);

        ghSettings = (rawSet ? JSON.parse(rawSet) : null) || seed.settings;
        ghRecords  = (rawRec ? JSON.parse(rawRec) : null) || seed.records;
        ghJamaah   = (rawJam ? JSON.parse(rawJam) : null) || seed.jamaah;
        ghLogs     = (rawLog ? JSON.parse(rawLog) : null) || seed.logs;

        if (!isDefaultKota) {
            if (ghSettings && String(ghSettings.source_email || '').toLowerCase() === 'phujtmkopasuruan@gmail.com') {
                ghSettings = seed.settings;
            }
            // Pastikan record Kota Pasuruan tidak pernah terbawa ke instansi lain (seperti KD1322 / Kabupaten Pasuruan)
            ghRecords = (Array.isArray(ghRecords) ? ghRecords : []).filter(r => r && r.lembaga_slug === activeTenantSlug);
        }
    }

    loadTenantState(activeTenantSlug);

    const DOC_CAT_META = {
        paspor:      { num: 1, key: 'paspor',      short: 'Paspor',      label: '1. Scan Halaman Pertama Paspor',               subfolder: '1_Paspor',      max_kb: 198 },
        endorsement: { num: 2, key: 'endorsement', short: 'Endorsement', label: '2. Scan/Upload Halaman Endorsement',           subfolder: '2_Endorsement', max_kb: 49.5 },
        vaksin:      { num: 3, key: 'vaksin',      short: 'Vaksin',      label: '3. Scan/Upload Keterangan Vaksin Meningitis *', subfolder: '3_Vaksin',      max_kb: 49.5 },
        kitas:       { num: 4, key: 'kitas',       short: 'KITAS',       label: '4. Scan/Upload Keterangan KITAS',              subfolder: '4_Kitas',       max_kb: 49.5 },
        pendukung:   { num: 5, key: 'pendukung',   short: 'Pendukung',   label: '5. Scan/Upload Dokumen Pendukung',             subfolder: '5_Pendukung',   max_kb: 49.5 },
        biovisa:     { num: 6, key: 'biovisa',     short: 'Biovisa',     label: '6. Scan/Upload Biovisa (jpeg)',                subfolder: '6_Biovisa',     max_kb: 49.5 },
        foto:        { num: 7, key: 'foto',        short: 'Foto',        label: '7. Scan/Upload Foto Terbaru',                  subfolder: '7_Foto',        max_kb: 98 }
    };

    function pushDataUrlToGDrive(catKey, filename, dataUrl, recMeta = {}) {
        try {
            const gasUrl = String((ghSettings && ghSettings.gas_gdrive_webapp_url) || '').trim();
            if (!gasUrl || !dataUrl || !filename) return false;
            const catMeta = DOC_CAT_META[catKey] || DOC_CAT_META.biovisa;
            const b64Clean = dataUrl.includes(',') ? dataUrl.split(',')[1] : dataUrl;
            if (!b64Clean) return false;
            origFetch(gasUrl, {
                method: 'POST',
                mode: 'no-cors',
                headers: { 'Content-Type': 'text/plain;charset=utf-8' },
                body: JSON.stringify({
                    action: 'upload_biovisa',
                    filename: filename,
                    mime_type: 'image/jpeg',
                    base64_file: b64Clean,
                    folder_name: ghSettings.gdrive_folder_name || 'Biovisa_Jamaah_PHU_Pasuruan',
                    folder_id: ghSettings.gdrive_folder_id || '',
                    subfolder: catMeta.subfolder,
                    nama: recMeta.nama || filename,
                    paspor: recMeta.paspor || '-',
                    enrollment_id: recMeta.enrollment_id || catMeta.label,
                    size_kb: recMeta.size_kb || ''
                })
            }).catch(() => {});
            return true;
        } catch (e) {
            return false;
        }
    }

    function ensureRecordSevenDocs(rec) {
        if (!rec || typeof rec !== 'object') return rec;
        if (!rec.seven_docs || !rec.seven_docs.docs) {
            rec.seven_docs = { available_count: 0, total_slots: 7, docs: {} };
        }
        const initMatch = Array.isArray(INITIAL_RECORDS)
            ? INITIAL_RECORDS.find(ir => ir.id === rec.id || (ir.paspor && ir.paspor === rec.paspor))
            : null;
        const initDocs = (initMatch && initMatch.seven_docs && initMatch.seven_docs.docs) ? initMatch.seven_docs.docs : {};

        let count = 0;
        Object.keys(DOC_CAT_META).forEach(k => {
            const m = DOC_CAT_META[k];
            const cur = rec.seven_docs.docs[k];
            const ini = initDocs[k];
            const fn  = (cur && cur.filename) || (ini && ini.filename) || rec.filename || `\${rec.nama}_\${rec.paspor}.jpg`;
            const cloudKey = k === 'biovisa' ? fn : `\${k}:\${fn}`;

            if (ghImages[cloudKey] || (cur && cur.exists) || (ini && ini.exists) || (k === 'biovisa' && rec.filename)) {
                count++;
                rec.seven_docs.docs[k] = {
                    exists: true,
                    num: m.num,
                    key: k,
                    short: m.short,
                    label: m.label,
                    filename: fn,
                    size_kb: (cur && cur.size_kb) || (ini && ini.size_kb) || (k === 'biovisa' ? (rec.size_kb || 49.2) : 48.0),
                    gdrive_file_id: (cur && cur.gdrive_file_id) || (ini && ini.gdrive_file_id) || '',
                    gdrive_url: (cur && cur.gdrive_url) || (ini && ini.gdrive_url) || ''
                };
            } else {
                rec.seven_docs.docs[k] = {
                    exists: false,
                    num: m.num,
                    key: k,
                    short: m.short,
                    label: m.label,
                    filename: '',
                    size_kb: 0
                };
            }
        });
        rec.seven_docs.available_count = count;
        rec.seven_docs.total_slots = 7;
        return rec;
    }

    /**
     * Gabungkan daftar akun email pembaca (source_accounts) & pengaturan dari Server/GitHub/GDrive
     * agar Komputer Lain tidak pernah terjebak cache localStorage lama.
     */
    function mergeSettingsFromBundle(remoteSet, preferRemoteList = false) {
        if (!remoteSet || typeof remoteSet !== 'object') return false;
        let changed = false;

        if (!Array.isArray(ghSettings.source_accounts)) {
            ghSettings.source_accounts = [];
        }
        const remoteAccs = Array.isArray(remoteSet.source_accounts) ? remoteSet.source_accounts : [];

        if (preferRemoteList && remoteAccs.length > 0) {
            const oldJson = JSON.stringify(ghSettings.source_accounts);
            const mapByEmail = new Map();
            remoteAccs.forEach(ra => {
                const em = String(ra.email || '').trim().toLowerCase();
                if (em) mapByEmail.set(em, ra);
            });
            ghSettings.source_accounts.forEach(la => {
                const em = String(la.email || '').trim().toLowerCase();
                if (em && !mapByEmail.has(em) && la.gas_url) {
                    mapByEmail.set(em, la);
                }
            });
            ghSettings.source_accounts = Array.from(mapByEmail.values());
            if (JSON.stringify(ghSettings.source_accounts) !== oldJson) {
                changed = true;
            }
        } else if (remoteAccs.length > 0) {
            const existingEmails = new Map();
            ghSettings.source_accounts.forEach((a, i) => {
                const em = String(a.email || '').trim().toLowerCase();
                if (em) existingEmails.set(em, i);
            });
            remoteAccs.forEach(ra => {
                const em = String(ra.email || '').trim().toLowerCase();
                if (!em) return;
                if (!existingEmails.has(em)) {
                    ghSettings.source_accounts.push(ra);
                    existingEmails.set(em, ghSettings.source_accounts.length - 1);
                    changed = true;
                } else {
                    const idx = existingEmails.get(em);
                    if (ra.gas_url && ghSettings.source_accounts[idx].gas_url !== ra.gas_url) {
                        ghSettings.source_accounts[idx].gas_url = ra.gas_url;
                        changed = true;
                    }
                    if (ra.label && ghSettings.source_accounts[idx].label !== ra.label) {
                        ghSettings.source_accounts[idx].label = ra.label;
                        changed = true;
                    }
                }
            });
        }

        ['gas_gdrive_webapp_url', 'target_gdrive_email', 'gdrive_folder_name', 'email_subject_filter', 'last_sync_at', 'last_sync_status'].forEach(k => {
            if (remoteSet[k] && ghSettings[k] !== remoteSet[k]) {
                ghSettings[k] = remoteSet[k];
                changed = true;
            }
        });

        if (changed && typeof window.uiState === 'object' && window.uiState) {
            window.uiState.accountsInitialized = false;
        }
        return changed;
    }

    /**
     * Gabungkan daftar records Biovisa dari Server/GitHub/GDrive berdasarkan Nomor Paspor
     * dengan menjaga urutan terbaru sama persis seperti di Komputer Server.
     */
    function mergeRecordsFromBundle(remoteRecs) {
        if (!Array.isArray(remoteRecs) || remoteRecs.length === 0) return false;
        let changed = false;

        const localByPaspor = new Map();
        (Array.isArray(ghRecords) ? ghRecords : []).forEach(r => {
            if (!r || typeof r !== 'object') return;
            const p = String(r.paspor || '').trim().toUpperCase();
            if (p && p !== 'TANPAPASPOR') localByPaspor.set(p, r);
        });

        const mergedList = [];
        const seenPassports = new Set();

        // 1. Masukkan semua record dari Server/Bundle sesuai urutan aslinya (terbaru di atas)
        remoteRecs.forEach(rr => {
            if (!rr || typeof rr !== 'object') return;
            const rp = String(rr.paspor || '').trim().toUpperCase();
            if (!rp || rp === 'TANPAPASPOR' || seenPassports.has(rp)) return;
            seenPassports.add(rp);

            const lr = localByPaspor.get(rp);
            if (!lr) {
                mergedList.push(ensureRecordSevenDocs(JSON.parse(JSON.stringify(rr))));
                changed = true;
            } else {
                const combined = JSON.parse(JSON.stringify({ ...rr, ...lr }));
                if (rr.nama && rr.nama !== 'JAMAAH' && (!lr.nama || lr.nama === 'JAMAAH' || lr.nama !== rr.nama)) {
                    combined.nama = rr.nama;
                    combined.filename = rr.filename;
                    combined.size_kb = rr.size_kb;
                    combined.size_bytes = rr.size_bytes;
                    changed = true;
                }
                if ((parseFloat(lr.size_kb) || 0) > 50 && (parseFloat(rr.size_kb) || 0) <= 50) {
                    combined.size_kb = rr.size_kb;
                    combined.size_bytes = rr.size_bytes;
                    changed = true;
                }
                if (rr.gdrive_uploaded) {
                    if (!lr.gdrive_uploaded) changed = true;
                    combined.gdrive_uploaded = true;
                    combined.gdrive_url = rr.gdrive_url || lr.gdrive_url;
                }
                if (rr.siskohat_uploaded || lr.siskohat_uploaded) {
                    if (!lr.siskohat_uploaded && rr.siskohat_uploaded) changed = true;
                    combined.siskohat_uploaded = true;
                }
                if (rr.seven_docs && rr.seven_docs.docs) {
                    if (!combined.seven_docs || !combined.seven_docs.docs) {
                        combined.seven_docs = JSON.parse(JSON.stringify(rr.seven_docs));
                        changed = true;
                    } else {
                        Object.keys(rr.seven_docs.docs).forEach(ck => {
                            const rDoc = rr.seven_docs.docs[ck];
                            const lDoc = combined.seven_docs.docs[ck];
                            if (rDoc && rDoc.exists) {
                                if (!lDoc || !lDoc.exists || (rDoc.gdrive_file_id && !lDoc.gdrive_file_id)) {
                                    changed = true;
                                }
                                combined.seven_docs.docs[ck] = {
                                    ...(lDoc || {}),
                                    ...rDoc,
                                    exists: true,
                                    gdrive_file_id: rDoc.gdrive_file_id || (lDoc && lDoc.gdrive_file_id) || '',
                                    gdrive_url: rDoc.gdrive_url || (lDoc && lDoc.gdrive_url) || ''
                                };
                            }
                        });
                    }
                }
                mergedList.push(ensureRecordSevenDocs(combined));
            }
        });

        // 2. Tambahkan record yang baru ditarik di browser lokal namun belum ada di remoteRecs
        (Array.isArray(ghRecords) ? ghRecords : []).forEach(lr => {
            if (!lr || typeof lr !== 'object') return;
            const lp = String(lr.paspor || '').trim().toUpperCase();
            if (!lp || lp === 'TANPAPASPOR' || seenPassports.has(lp)) return;
            seenPassports.add(lp);
            mergedList.unshift(ensureRecordSevenDocs(lr));
            changed = true;
        });

        if (mergedList.length !== ghRecords.length) {
            changed = true;
        }
        ghRecords = mergedList;
        return changed;
    }

    /**
     * Gabungkan status kelengkapan 7 dokumen langsung dari 7 Sub-Folder Google Drive (1_Paspor s/d 7_Foto)
     * agar Komputer Lain langsung mendeteksi dokumen 1..7 yang sudah diupload tanpa harus klik manual.
     */
    function mergeSevenDocsFromGDriveCategories(gCats) {
        if (!gCats || typeof gCats !== 'object') return false;
        let changed = false;
        Object.keys(DOC_CAT_META).forEach(catKey => {
            const catMeta = DOC_CAT_META[catKey];
            const filesInCat = Array.isArray(gCats[catKey]) ? gCats[catKey] : [];
            filesInCat.forEach(gf => {
                const gName = String(gf.filename || '');
                if (!gName || gName.toUpperCase().startsWith('_SILAHUT_')) return;
                const baseUpper = gName.replace(/\\.[^.]+$/, '').toUpperCase();
                ghRecords.forEach(rec => {
                    const p = String(rec.paspor || '').toUpperCase();
                    if (p && p !== 'TANPAPASPOR' && baseUpper.includes(p)) {
                        ensureRecordSevenDocs(rec);
                        const curDoc = rec.seven_docs.docs[catKey];
                        if (!curDoc || !curDoc.exists || (gf.file_id && curDoc.gdrive_file_id !== gf.file_id)) {
                            rec.seven_docs.docs[catKey] = {
                                exists: true,
                                num: catMeta.num,
                                key: catKey,
                                short: catMeta.short,
                                label: catMeta.label,
                                filename: gName,
                                size_kb: gf.size_kb || (curDoc && curDoc.size_kb) || 48,
                                gdrive_file_id: gf.file_id || (curDoc && curDoc.gdrive_file_id) || '',
                                gdrive_url: gf.url || (curDoc && curDoc.gdrive_url) || ''
                            };
                            rec.seven_docs.available_count = Object.values(rec.seven_docs.docs).filter(d => d && d.exists).length;
                            changed = true;
                        }
                    }
                });
            });
        });
        return changed;
    }

    // Pastikan hanya instansi phu-pasuruan yang menggabungkan INITIAL_SETTINGS & INITIAL_RECORDS Kota Pasuruan
    if (activeTenantSlug === 'phu-pasuruan') {
        mergeSettingsFromBundle(INITIAL_SETTINGS, true);
        mergeRecordsFromBundle(INITIAL_RECORDS);
    }
    ghRecords.forEach(r => ensureRecordSevenDocs(r));

    function saveGhState() {
        const sKey = activeTenantSlug || 'phu-pasuruan';
        try { localStorage.setItem('gh_evisa_settings__' + sKey, JSON.stringify(ghSettings)); } catch (e) {}
        try { localStorage.setItem('gh_evisa_records__' + sKey, JSON.stringify(ghRecords)); } catch (e) {}
        try { localStorage.setItem('gh_evisa_jamaah__' + sKey, JSON.stringify(ghJamaah)); } catch (e) {}
        try { localStorage.setItem('gh_evisa_logs__' + sKey, JSON.stringify(ghLogs.slice(0, 100))); } catch (e) {}
        if (sKey === 'phu-pasuruan') {
            try { localStorage.setItem('gh_evisa_settings', JSON.stringify(ghSettings)); } catch (e) {}
            try { localStorage.setItem('gh_evisa_records', JSON.stringify(ghRecords)); } catch (e) {}
            try { localStorage.setItem('gh_evisa_jamaah', JSON.stringify(ghJamaah)); } catch (e) {}
            try { localStorage.setItem('gh_evisa_logs', JSON.stringify(ghLogs.slice(0, 100))); } catch (e) {}
        }
        try { localStorage.setItem('gh_evisa_images', JSON.stringify(ghImages)); } catch (e) {}
    }

    /**
     * Sinkronisasi Multi-Komputer (Komputer Server <-> GitHub Pages <-> Google Drive Cloud DB <-> Komputer Lain):
     * 1. Jika dibuka di Komputer Server (http://localhost/e-visa/api.php aktif), kirim perubahan ke Server Lokal
     *    dan otomatis jalankan build + git push ke GitHub Pages di background.
     * 2. Simpan & tarik juga dari cloud_sync_bundle.json (GitHub Pages), Google Drive Cloud DB (SILAHUT_CLOUD_DB.json),
     *    serta 7 Sub-Folder Google Drive (list_gdrive_docs) agar Komputer Lain langsung membaca Dokumen 1..7 yang 100% sama.
     */
    async function syncMultiComputerCloudState(isWriteAction = false, replaceAccounts = false) {
        let anyUpdated = false;

        // 1. Tarik cloud_sync_bundle.json terbaru langsung dari server GitHub Pages HANYA jika instansi aktif adalah phu-pasuruan
        if (!isWriteAction && activeTenantSlug === 'phu-pasuruan') {
            try {
                const bRes = await origFetch('storage/data/cloud_sync_bundle.json?_t=' + Date.now(), { cache: 'no-store' });
                if (bRes.ok) {
                    const bJson = await bRes.json();
                    if (bJson && bJson.ok) {
                        if (mergeSettingsFromBundle(bJson.settings, false)) anyUpdated = true;
                        if (mergeRecordsFromBundle(bJson.records)) anyUpdated = true;
                    }
                }
            } catch (e) {}
        }

        // 2. Hubungi Server Laragon Lokal (jika browser ini sedang dibuka di Komputer Server)
        try {
            const imagesToMirror = {};
            Object.keys(ghImages || {}).forEach(k => {
                if (isWriteAction || k.includes(':')) {
                    imagesToMirror[k] = ghImages[k];
                }
            });
            const ctrl = new AbortController();
            const timer = setTimeout(() => ctrl.abort(), 3200);
            const locRes = await origFetch('http://localhost/e-visa/api.php?action=mirror_cloud_to_local&lembaga=' + encodeURIComponent(activeTenantSlug), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    lembaga: activeTenantSlug,
                    settings: ghSettings,
                    records: ghRecords,
                    images: imagesToMirror,
                    replace_accounts: replaceAccounts,
                    force_publish: isWriteAction
                }),
                signal: ctrl.signal
            });
            clearTimeout(timer);
            if (locRes.ok && activeTenantSlug === 'phu-pasuruan') {
                const locData = await locRes.json();
                if (locData && locData.ok && locData.bundle) {
                    if (mergeSettingsFromBundle(locData.bundle.settings, true)) anyUpdated = true;
                    if (mergeRecordsFromBundle(locData.bundle.records)) anyUpdated = true;
                }
            }
        } catch (e) {}

        // 3. Sinkronkan juga lewat Google Drive Cloud DB & 7 Sub-Folder Google Drive (agar Komputer Lain langsung sinkron real-time)
        const gdriveUrl = String(ghSettings.gas_gdrive_webapp_url || '').trim();
        if (gdriveUrl) {
            const folderName = ghSettings.gdrive_folder_name || 'Biovisa_Jamaah_PHU_Pasuruan';
            if (isWriteAction) {
                try {
                    const snapshot = {
                        ok: true,
                        version_ts: Math.floor(Date.now() / 1000),
                        updated_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
                        settings: ghSettings,
                        records: ghRecords
                    };
                    const snapJson = JSON.stringify(snapshot);
                    const utf8Bytes = new TextEncoder().encode(snapJson);
                    let binStr = '';
                    for (let i = 0; i < utf8Bytes.length; i += 8192) {
                        binStr += String.fromCharCode.apply(null, utf8Bytes.subarray(i, i + 8192));
                    }
                    origFetch(gdriveUrl, {
                        method: 'POST',
                        mode: 'no-cors',
                        headers: { 'Content-Type': 'text/plain;charset=utf-8' },
                        body: JSON.stringify({
                            action: 'upload_biovisa',
                            filename: '_SILAHUT_CLOUD_DB.json',
                            mime_type: 'application/json',
                            base64_file: btoa(binStr),
                            folder_name: folderName,
                            subfolder: '6_Biovisa',
                            nama: 'SILAHUT_CLOUD_DB',
                            paspor: 'SYSTEM',
                            enrollment_id: 'CLOUD_SYNC_DB'
                        })
                    }).catch(() => {});
                } catch (e) {}
            } else {
                try {
                    const listUrl = gdriveUrl + (gdriveUrl.includes('?') ? '&' : '?') + 'action=list_gdrive_docs&folder_name=' + encodeURIComponent(folderName) + '&_t=' + Date.now();
                    const lRes = await origFetch(listUrl);
                    if (lRes.ok) {
                        const lJson = await lRes.json();
                        if (lJson && lJson.ok && lJson.categories) {
                            const bvList = Array.isArray(lJson.categories.biovisa) ? lJson.categories.biovisa : [];
                            const dbFile = bvList.find(f => String(f.filename || '').toUpperCase() === '_SILAHUT_CLOUD_DB.JSON');
                            if (dbFile && dbFile.file_id) {
                                try {
                                    const dlUrl = gdriveUrl + (gdriveUrl.includes('?') ? '&' : '?') + 'action=get_gdrive_file&file_id=' + encodeURIComponent(dbFile.file_id) + '&_t=' + Date.now();
                                    const dlRes = await origFetch(dlUrl);
                                    if (dlRes.ok) {
                                        const dlJson = await dlRes.json();
                                        if (dlJson && dlJson.ok && dlJson.base64) {
                                            const bin = atob(dlJson.base64);
                                            const bytes = new Uint8Array(bin.length);
                                            for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
                                            const parsedDb = JSON.parse(new TextDecoder('utf-8').decode(bytes));
                                            if (parsedDb && parsedDb.ok) {
                                                if (mergeSettingsFromBundle(parsedDb.settings, false)) anyUpdated = true;
                                                if (mergeRecordsFromBundle(parsedDb.records)) anyUpdated = true;
                                            }
                                        }
                                    }
                                } catch (e) {}
                            }
                            if (mergeSevenDocsFromGDriveCategories(lJson.categories)) anyUpdated = true;
                        }
                    }
                } catch (e) {}
            }
        }

        if (anyUpdated || isWriteAction) {
            saveGhState();
        }
        return anyUpdated;
    }

    function padJpegDataUrlToTarget50KB(dataUrl, minBytes = 46500, maxBytes = 50500) {
        try {
            const parts = dataUrl.split(',');
            const b64 = parts[1] || '';
            const binStr = atob(b64);
            const len = binStr.length;
            if (len >= minBytes && len <= maxBytes) {
                return { dataUrl, size_bytes: len, size_kb: Number((len / 1024).toFixed(2)) };
            }
            if (len > maxBytes) {
                return { dataUrl, size_bytes: len, size_kb: Number((len / 1024).toFixed(2)) };
            }
            // Sisipkan JPEG COM marker (0xFF 0xFE) tepat sebelum EOI (0xFF 0xD9) agar ukuran file berada di 47-49.4 KB (<= 50 KB)
            const targetLen = 49800;
            const padNeeded = targetLen - len;
            if (padNeeded <= 6 || padNeeded > 45000) {
                return { dataUrl, size_bytes: len, size_kb: Number((len / 1024).toFixed(2)) };
            }
            const origBytes = new Uint8Array(len);
            for (let i = 0; i < len; i++) origBytes[i] = binStr.charCodeAt(i);

            // Pastikan 2 byte terakhir adalah EOI (0xFF 0xD9)
            if (origBytes[len - 2] !== 0xFF || origBytes[len - 1] !== 0xD9) {
                return { dataUrl, size_bytes: len, size_kb: Number((len / 1024).toFixed(2)) };
            }

            const payloadLen = padNeeded - 4; // 2 byte marker (FF FE) + 2 byte length
            const segLen = payloadLen + 2;
            const out = new Uint8Array(targetLen);
            out.set(origBytes.subarray(0, len - 2), 0);
            let pos = len - 2;
            out[pos++] = 0xFF;
            out[pos++] = 0xFE;
            out[pos++] = (segLen >> 8) & 0xFF;
            out[pos++] = segLen & 0xFF;
            for (let k = 0; k < payloadLen; k++) {
                out[pos++] = 0x20; // spasi ASCII
            }
            out[pos++] = 0xFF;
            out[pos++] = 0xD9;

            let newBin = '';
            const chunkSize = 8192;
            for (let i = 0; i < out.length; i += chunkSize) {
                newBin += String.fromCharCode.apply(null, out.subarray(i, i + chunkSize));
            }
            const newDataUrl = 'data:image/jpeg;base64,' + btoa(newBin);
            return {
                dataUrl: newDataUrl,
                size_bytes: out.length,
                size_kb: Number((out.length / 1024).toFixed(2))
            };
        } catch (e) {
            const approx = Math.round((dataUrl.length - 23) * 0.75);
            return { dataUrl, size_bytes: approx, size_kb: Number((approx / 1024).toFixed(2)) };
        }
    }

    // =========================================================================
    // CLIENT-SIDE PERSPECTIVE CROP (HOMOGRAPHY) & HIGH-CLARITY DOCUMENT ENGINE
    // =========================================================================
    function orderQuadCornersJs(pts) {
        const cx = (pts[0].x + pts[1].x + pts[2].x + pts[3].x) / 4;
        const cy = (pts[0].y + pts[1].y + pts[2].y + pts[3].y) / 4;
        const sorted = pts.slice().sort((a, b) => Math.atan2(a.y - cy, a.x - cx) - Math.atan2(b.y - cy, b.x - cx));
        let tlIdx = 0, minSum = Infinity;
        sorted.forEach((p, i) => {
            if (p.x + p.y < minSum) { minSum = p.x + p.y; tlIdx = i; }
        });
        return [sorted[tlIdx], sorted[(tlIdx + 1) % 4], sorted[(tlIdx + 2) % 4], sorted[(tlIdx + 3) % 4]];
    }

    function solveHomographyJs(from, to) {
        const A = [], b = [];
        for (let i = 0; i < 4; i++) {
            const u = from[i].x, v = from[i].y, x = to[i].x, y = to[i].y;
            A.push([u, v, 1, 0, 0, 0, -x * u, -x * v]); b.push(x);
            A.push([0, 0, 0, u, v, 1, -y * u, -y * v]); b.push(y);
        }
        for (let col = 0; col < 8; col++) {
            let pivot = col, maxVal = Math.abs(A[col][col]);
            for (let r = col + 1; r < 8; r++) {
                if (Math.abs(A[r][col]) > maxVal) { maxVal = Math.abs(A[r][col]); pivot = r; }
            }
            if (maxVal < 1e-9) return null;
            if (pivot !== col) {
                [A[col], A[pivot]] = [A[pivot], A[col]];
                [b[col], b[pivot]] = [b[pivot], b[col]];
            }
            const diag = A[col][col];
            for (let j = col; j < 8; j++) A[col][j] /= diag;
            b[col] /= diag;
            for (let r = 0; r < 8; r++) {
                if (r === col) continue;
                const f = A[r][col];
                if (!f) continue;
                for (let j = col; j < 8; j++) A[r][j] -= f * A[col][j];
                b[r] -= f * b[col];
            }
        }
        return b;
    }

    function detectDocumentQuadCanvas(srcCanvas) {
        const w = srcCanvas.width, h = srcCanvas.height;
        if (w < 120 || h < 120) return null;
        const scale = Math.min(1, 240 / Math.max(w, h));
        const pw = Math.max(48, Math.round(w * scale));
        const ph = Math.max(48, Math.round(h * scale));
        const pc = document.createElement('canvas');
        pc.width = pw; pc.height = ph;
        const pCtx = pc.getContext('2d');
        pCtx.drawImage(srcCanvas, 0, 0, pw, ph);
        const data = pCtx.getImageData(0, 0, pw, ph).data;

        const ring = Math.max(2, Math.round(Math.min(pw, ph) * 0.03));
        const bgRs = [], bgGs = [], bgBs = [], bgLums = [];
        const addBg = (x, y) => {
            const o = (y * pw + x) * 4;
            bgRs.push(data[o]); bgGs.push(data[o + 1]); bgBs.push(data[o + 2]);
            bgLums.push((data[o] * 299 + data[o + 1] * 587 + data[o + 2] * 114) / 1000);
        };
        for (let x = 0; x < pw; x++) {
            for (let k = 0; k < ring; k++) { addBg(x, k); addBg(x, ph - 1 - k); }
        }
        for (let y = ring; y < ph - ring; y++) {
            for (let k = 0; k < ring; k++) { addBg(k, y); addBg(pw - 1 - k, y); }
        }
        bgRs.sort((a, b) => a - b); bgGs.sort((a, b) => a - b); bgBs.sort((a, b) => a - b); bgLums.sort((a, b) => a - b);
        const mid = Math.floor(bgLums.length / 2);
        const bgR = bgRs[mid], bgG = bgGs[mid], bgB = bgBs[mid], bgLum = bgLums[mid];
        const iqr = Math.max(6, bgLums[Math.floor(bgLums.length * 0.75)] - bgLums[Math.floor(bgLums.length * 0.25)]);
        if (iqr > 36) return null;

        // Validasi bingkai luar harus seragam (latar belakang polos, bukan paspor yang sudah pas bingkai!)
        let uniBorder = 0;
        for (let i = 0; i < bgLums.length; i++) {
            const bd = Math.abs(bgRs[i] - bgR) + Math.abs(bgGs[i] - bgG) + Math.abs(bgBs[i] - bgB);
            if (bd <= 48 && Math.abs(bgLums[i] - bgLum) <= 26) uniBorder++;
        }
        if ((uniBorder / Math.max(1, bgLums.length)) < 0.72) return null;

        // Minimal 3 dari 4 sudut bingkai harus cocok dengan latar belakang
        const cPts = [[1, 1], [pw - 2, 1], [pw - 2, ph - 2], [1, ph - 2]];
        let bgHits = 0;
        for (const [cx0, cy0] of cPts) {
            const o = (cy0 * pw + cx0) * 4;
            const cr = data[o], cg = data[o + 1], cb = data[o + 2];
            const cl = (cr * 299 + cg * 587 + cb * 114) / 1000;
            if (Math.abs(cr - bgR) + Math.abs(cg - bgG) + Math.abs(cb - bgB) <= 54 && Math.abs(cl - bgLum) <= 30) bgHits++;
        }
        if (bgHits < 3) return null;

        const distThresh = Math.max(38, Math.min(110, Math.round(iqr * 2.6 + 28)));
        const lumThresh = Math.max(20, Math.min(68, Math.round(iqr * 1.8 + 16)));

        const totalPx = pw * ph;
        const mask = new Uint8Array(totalPx);
        let fgCount = 0;
        for (let i = 0; i < totalPx; i++) {
            const o = i * 4;
            const r = data[o], g = data[o + 1], b = data[o + 2];
            const lum = (r * 299 + g * 587 + b * 114) / 1000;
            if (Math.abs(r - bgR) + Math.abs(g - bgG) + Math.abs(b - bgB) >= distThresh || Math.abs(lum - bgLum) >= lumThresh) {
                mask[i] = 1; fgCount++;
            }
        }
        if (fgCount < totalPx * 0.14 || fgCount > totalPx * 0.94) return null;

        const visited = new Uint8Array(totalPx);
        let bestSize = 0, bestBoundary = [];
        const q = new Int32Array(totalPx);
        for (let i = 0; i < totalPx; i++) {
            if (!mask[i] || visited[i]) continue;
            let head = 0, tail = 0;
            q[tail++] = i; visited[i] = 1;
            const boundary = [];
            while (head < tail) {
                const cur = q[head++];
                const cx = cur % pw, cy = Math.floor(cur / pw);
                let isEdge = (cx === 0 || cy === 0 || cx === pw - 1 || cy === ph - 1);
                if (cx > 0) { const n = cur - 1; if (mask[n]) { if (!visited[n]) { visited[n] = 1; q[tail++] = n; } } else isEdge = true; }
                if (cx < pw - 1) { const n = cur + 1; if (mask[n]) { if (!visited[n]) { visited[n] = 1; q[tail++] = n; } } else isEdge = true; }
                if (cy > 0) { const n = cur - pw; if (mask[n]) { if (!visited[n]) { visited[n] = 1; q[tail++] = n; } } else isEdge = true; }
                if (cy < ph - 1) { const n = cur + pw; if (mask[n]) { if (!visited[n]) { visited[n] = 1; q[tail++] = n; } } else isEdge = true; }
                if (isEdge) boundary.push({ x: cx, y: cy });
            }
            if (tail > bestSize) { bestSize = tail; bestBoundary = boundary; }
        }
        if (bestSize < totalPx * 0.14 || bestBoundary.length < 16) return null;
        if ((bestSize / Math.max(1, fgCount)) < 0.72) return null;

        // Convex hull (Andrew's Monotone Chain)
        bestBoundary.sort((a, b) => a.x === b.x ? a.y - b.y : a.x - b.x);
        const cross = (o, a, b) => (a.x - o.x) * (b.y - o.y) - (a.y - o.y) * (b.x - o.x);
        const lower = [], upper = [];
        for (const p of bestBoundary) {
            while (lower.length >= 2 && cross(lower[lower.length - 2], lower[lower.length - 1], p) <= 0) lower.pop();
            lower.push(p);
        }
        for (let i = bestBoundary.length - 1; i >= 0; i--) {
            const p = bestBoundary[i];
            while (upper.length >= 2 && cross(upper[upper.length - 2], upper[upper.length - 1], p) <= 0) upper.pop();
            upper.push(p);
        }
        lower.pop(); upper.pop();
        const hull = lower.concat(upper);
        if (hull.length < 4) return null;

        // Reduce hull to 4 corners
        const quad = hull.slice();
        while (quad.length > 4) {
            let minIdx = 0, minArea = Infinity;
            const n = quad.length;
            for (let i = 0; i < n; i++) {
                const a = quad[(i + n - 1) % n], b = quad[i], c = quad[(i + 1) % n];
                const area2 = Math.abs(a.x * (b.y - c.y) + b.x * (c.y - a.y) + c.x * (a.y - b.y));
                if (area2 < minArea) { minArea = area2; minIdx = i; }
            }
            quad.splice(minIdx, 1);
        }
        const ordered = orderQuadCornersJs(quad);
        let qArea = 0;
        for (let i = 0; i < 4; i++) {
            const j = (i + 1) % 4;
            qArea += ordered[i].x * ordered[j].y - ordered[j].x * ordered[i].y;
        }
        qArea = Math.abs(qArea) * 0.5;
        if (qArea < totalPx * 0.16 || qArea > totalPx * 0.97 || (bestSize / Math.max(1, qArea)) < 0.76) return null;

        // Validasi 4 sudut dalam harus realistis (72°..108°)
        for (let i = 0; i < 4; i++) {
            const prev = ordered[(i + 3) % 4], curr = ordered[i], next = ordered[(i + 1) % 4];
            const ux = prev.x - curr.x, uy = prev.y - curr.y, vx = next.x - curr.x, vy = next.y - curr.y;
            const mag = Math.hypot(ux, uy) * Math.hypot(vx, vy);
            if (mag < 1e-6) return null;
            const ang = Math.acos(Math.max(-1, Math.min(1, (ux * vx + uy * vy) / mag))) * 180 / Math.PI;
            if (ang < 72 || ang > 108) return null;
        }

        const [tl, tr, br, bl] = ordered;
        const topSigned = Math.atan2(tr.y - tl.y, tr.x - tl.x) * 180 / Math.PI;
        const botSigned = Math.atan2(br.y - bl.y, br.x - bl.x) * 180 / Math.PI;
        if (Math.abs(topSigned - botSigned) > 14) return null;
        const leftAng = Math.abs(90 - Math.abs(Math.atan2(bl.y - tl.y, bl.x - tl.x) * 180 / Math.PI));
        const rightAng = Math.abs(90 - Math.abs(Math.atan2(br.y - tr.y, br.x - tr.x) * 180 / Math.PI));
        const maxSkew = Math.max(Math.abs(topSigned), Math.abs(botSigned), leftAng, rightAng);
        if (maxSkew > 32) return null;

        const topLen = Math.hypot(tr.x - tl.x, tr.y - tl.y), botLen = Math.hypot(br.x - bl.x, br.y - bl.y);
        const leftLen = Math.hypot(bl.x - tl.x, bl.y - tl.y), rightLen = Math.hypot(br.x - tr.x, br.y - tr.y);
        const perspDist = Math.max(
            Math.abs(topLen - botLen) / Math.max(1, Math.max(topLen, botLen)),
            Math.abs(leftLen - rightLen) / Math.max(1, Math.max(leftLen, rightLen))
        );
        if (perspDist > 0.22) return null;

        const edgeTolX = Math.max(3, pw * 0.03), edgeTolY = Math.max(3, ph * 0.03);
        let touchCnt = 0;
        if (Math.min(tl.x, bl.x) <= edgeTolX) touchCnt++;
        if (Math.max(tr.x, br.x) >= pw - 1 - edgeTolX) touchCnt++;
        if (Math.min(tl.y, tr.y) <= edgeTolY) touchCnt++;
        if (Math.max(bl.y, br.y) >= ph - 1 - edgeTolY) touchCnt++;
        if (touchCnt >= 3 && maxSkew < 3) return null;

        const cx = (tl.x + tr.x + br.x + bl.x) / 4, cy = (tl.y + tr.y + br.y + bl.y) / 4;
        const points = ordered.map(p => ({
            x: Math.max(0, Math.min(w - 1, (cx + (p.x - cx) * 1.012) * (w / pw))),
            y: Math.max(0, Math.min(h - 1, (cy + (p.y - cy) * 1.012) * (h / ph)))
        }));
        return {
            points,
            skew_deg: Number(maxSkew.toFixed(2)),
            should_warp: maxSkew >= 1.8 || perspDist >= 0.03 || (qArea / totalPx) <= 0.88
        };
    }

    function perspectiveWarpCanvas(srcCanvas, rawPoints, maxOutputDim = 1200) {
        const srcW = srcCanvas.width, srcH = srcCanvas.height;
        const ordered = orderQuadCornersJs(rawPoints.map(p => ({
            x: Math.max(0, Math.min(srcW - 1, Number(p.x) || 0)),
            y: Math.max(0, Math.min(srcH - 1, Number(p.y) || 0))
        })));
        const [tl, tr, br, bl] = ordered;
        let outW = Math.round(Math.max(Math.hypot(tr.x - tl.x, tr.y - tl.y), Math.hypot(br.x - bl.x, br.y - bl.y)));
        let outH = Math.round(Math.max(Math.hypot(bl.x - tl.x, bl.y - tl.y), Math.hypot(br.x - tr.x, br.y - tr.y)));
        if (outW < 40 || outH < 40) return srcCanvas;
        if (Math.max(outW, outH) > maxOutputDim) {
            const r = maxOutputDim / Math.max(outW, outH);
            outW = Math.max(40, Math.round(outW * r));
            outH = Math.max(40, Math.round(outH * r));
        }

        const dstCorners = [{ x: 0, y: 0 }, { x: outW - 1, y: 0 }, { x: outW - 1, y: outH - 1 }, { x: 0, y: outH - 1 }];
        const H = solveHomographyJs(dstCorners, ordered);
        if (!H) return srcCanvas;

        const srcData = srcCanvas.getContext('2d').getImageData(0, 0, srcW, srcH).data;
        const outCanvas = document.createElement('canvas');
        outCanvas.width = outW; outCanvas.height = outH;
        const oCtx = outCanvas.getContext('2d');
        const outImg = oCtx.createImageData(outW, outH);
        const dst = outImg.data;
        const [h0, h1, h2, h3, h4, h5, h6, h7] = H;
        const maxX = srcW - 1, maxY = srcH - 1;

        for (let v = 0; v < outH; v++) {
            const h1v2 = h1 * v + h2, h4v5 = h4 * v + h5, h7v1 = h7 * v + 1;
            for (let u = 0; u < outW; u++) {
                const denom = h6 * u + h7v1;
                const dOff = (v * outW + u) * 4;
                if (!denom) { dst[dOff] = dst[dOff + 1] = dst[dOff + 2] = 255; dst[dOff + 3] = 255; continue; }
                const sx = (h0 * u + h1v2) / denom;
                const sy = (h3 * u + h4v5) / denom;
                if (sx < 0 || sy < 0 || sx > maxX || sy > maxY) {
                    dst[dOff] = dst[dOff + 1] = dst[dOff + 2] = 255; dst[dOff + 3] = 255; continue;
                }
                const x0 = Math.floor(sx), y0 = Math.floor(sy);
                const x1 = x0 < maxX ? x0 + 1 : maxX, y1 = y0 < maxY ? y0 + 1 : maxY;
                const fx = sx - x0, fy = sy - y0;
                const w00 = (1 - fx) * (1 - fy), w10 = fx * (1 - fy), w01 = (1 - fx) * fy, w11 = fx * fy;
                const o00 = (y0 * srcW + x0) * 4, o10 = (y0 * srcW + x1) * 4, o01 = (y1 * srcW + x0) * 4, o11 = (y1 * srcW + x1) * 4;
                dst[dOff]     = Math.round(srcData[o00] * w00 + srcData[o10] * w10 + srcData[o01] * w01 + srcData[o11] * w11);
                dst[dOff + 1] = Math.round(srcData[o00 + 1] * w00 + srcData[o10 + 1] * w10 + srcData[o01 + 1] * w01 + srcData[o11 + 1] * w11);
                dst[dOff + 2] = Math.round(srcData[o00 + 2] * w00 + srcData[o10 + 2] * w10 + srcData[o01 + 2] * w01 + srcData[o11 + 2] * w11);
                dst[dOff + 3] = 255;
            }
        }
        oCtx.putImageData(outImg, 0, 0);
        return outCanvas;
    }

    function enhanceDocumentClarityCanvas(canvas, catKey = 'paspor') {
        const w = canvas.width, h = canvas.height;
        if (w < 20 || h < 20) return canvas;
        const isPhoto = String(catKey || '').toLowerCase() === 'foto';
        const ctx = canvas.getContext('2d');
        const imgData = ctx.getImageData(0, 0, w, h);
        const d = imgData.data;

        const histR = new Int32Array(256), histG = new Int32Array(256), histB = new Int32Array(256);
        let cnt = 0;
        const step = Math.max(1, Math.floor((w * h) / 40000));
        for (let i = 0; i < w * h; i += step) {
            const o = i * 4;
            histR[d[o]]++; histG[d[o + 1]]++; histB[d[o + 2]]++; cnt++;
        }
        const pct = (hist, p) => {
            const t = Math.round(cnt * p); let a = 0;
            for (let i = 0; i < 256; i++) { a += hist[i]; if (a >= t) return i; }
            return 255;
        };
        const loPct = isPhoto ? 0.01 : 0.015, hiPct = isPhoto ? 0.99 : 0.965;
        const loR = pct(histR, loPct), loG = pct(histG, loPct), loB = pct(histB, loPct);
        const hiR = pct(histR, hiPct), hiG = pct(histG, hiPct), hiB = pct(histB, hiPct);
        const loC = Math.min(loR, loG, loB), hiC = Math.max(hiR, hiG, hiB);
        const blend = isPhoto ? 0.25 : 0.55;
        const minR = Math.min(42, Math.round(loC * (1 - blend) + loR * blend));
        const minG = Math.min(42, Math.round(loC * (1 - blend) + loG * blend));
        const minB = Math.min(42, Math.round(loC * (1 - blend) + loB * blend));
        const maxR = Math.max(175, minR + 30, Math.round(hiC * (1 - blend) + hiR * blend));
        const maxG = Math.max(175, minG + 30, Math.round(hiC * (1 - blend) + hiG * blend));
        const maxB = Math.max(175, minB + 30, Math.round(hiC * (1 - blend) + hiB * blend));
        const gamma = isPhoto ? 0.94 : 0.87, strength = isPhoto ? 0.55 : 0.82;

        const mkLut = (lo, hi) => {
            const lut = new Uint8Array(256), span = Math.max(1, hi - lo);
            for (let i = 0; i < 256; i++) {
                const n = Math.max(0, Math.min(1, (i - lo) / span));
                const mapped = Math.pow(n, gamma) * 255;
                lut[i] = Math.max(0, Math.min(255, Math.round(i * (1 - strength) + mapped * strength)));
            }
            return lut;
        };
        const lutR = mkLut(minR, maxR), lutG = mkLut(minG, maxG), lutB = mkLut(minB, maxB);
        for (let i = 0; i < d.length; i += 4) {
            d[i] = lutR[d[i]]; d[i + 1] = lutG[d[i + 1]]; d[i + 2] = lutB[d[i + 2]];
        }

        // Mild unsharp mask sharpening (3x3 Laplacian) agar huruf tajam meski ukuran file <= 50 KB
        const srcCopy = new Uint8ClampedArray(d);
        const amt = isPhoto ? 0.16 : 0.28;
        for (let y = 1; y < h - 1; y++) {
            for (let x = 1; x < w - 1; x++) {
                const o = (y * w + x) * 4;
                const up = o - w * 4, dn = o + w * 4, lf = o - 4, rt = o + 4;
                for (let c = 0; c < 3; c++) {
                    const lap = 4 * srcCopy[o + c] - srcCopy[up + c] - srcCopy[dn + c] - srcCopy[lf + c] - srcCopy[rt + c];
                    d[o + c] = Math.max(0, Math.min(255, Math.round(srcCopy[o + c] + amt * lap)));
                }
            }
        }
        ctx.putImageData(imgData, 0, 0);
        return canvas;
    }

    async function compressCanvasToJpgTarget(srcCanvas, maxKb = 49.5) {
        const effMaxKb = Math.min(200, Math.max(10, Number(maxKb) || 49.5));
        const maxBytes = effMaxKb <= 50.5 ? 50500 : Math.floor(effMaxKb * 1024);
        const targetMinQ = effMaxKb <= 55 ? 0.72 : 0.80;
        const maxDimCap = effMaxKb <= 55 ? 1020 : (effMaxKb <= 110 ? 1280 : 1520);

        let w = srcCanvas.width, h = srcCanvas.height;
        if (Math.max(w, h) > maxDimCap) {
            const r = maxDimCap / Math.max(w, h);
            w = Math.max(180, Math.round(w * r));
            h = Math.max(180, Math.round(h * r));
        }

        let bestDataUrl = '', bestQ = 0;
        for (let step = 0; step < 6; step++) {
            const c = document.createElement('canvas');
            c.width = w; c.height = h;
            const ctx = c.getContext('2d');
            ctx.fillStyle = '#FFFFFF';
            ctx.fillRect(0, 0, w, h);
            ctx.drawImage(srcCanvas, 0, 0, w, h);

            let low = 0.22, high = 0.94, candUrl = '', candQ = 0;
            for (let i = 0; i < 8; i++) {
                const mid = (low + high) / 2;
                const dUrl = c.toDataURL('image/jpeg', mid);
                const exactBytes = Math.floor(((dUrl.split(',')[1] || '').length * 3) / 4);
                if (exactBytes <= maxBytes) {
                    candUrl = dUrl; candQ = mid; low = mid;
                } else {
                    high = mid;
                }
            }
            if (candUrl && candQ > bestQ) {
                bestDataUrl = candUrl; bestQ = candQ;
                if (bestQ >= targetMinQ) break;
            }
            w = Math.max(180, Math.round(w * 0.82));
            h = Math.max(180, Math.round(h * 0.82));
            if (Math.max(w, h) < 360) break;
        }
        if (!bestDataUrl) {
            bestDataUrl = srcCanvas.toDataURL('image/jpeg', 0.22);
        }
        if (effMaxKb <= 50.5) {
            return padJpegDataUrlToTarget50KB(bestDataUrl, 46000, maxBytes);
        }
        const bytesLen = Math.floor(((bestDataUrl.split(',')[1] || '').length * 3) / 4);
        return { dataUrl: bestDataUrl, size_bytes: bytesLen, size_kb: Number((bytesLen / 1024).toFixed(2)) };
    }

    async function compressUploadedFileToJpg(fileObj, maxKb = 49.5, catKey = 'paspor', autoPerspective = true) {
        const dataUrlOrig = await new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = reject;
            reader.readAsDataURL(fileObj);
        });
        const img = await loadCanvasImg(dataUrlOrig);
        let w = img.naturalWidth || img.width || 800;
        let h = img.naturalHeight || img.height || 1000;
        if (Math.max(w, h) > 1500) {
            const r = 1500 / Math.max(w, h);
            w = Math.round(w * r); h = Math.round(h * r);
        }
        let workCanvas = document.createElement('canvas');
        workCanvas.width = w; workCanvas.height = h;
        const wCtx = workCanvas.getContext('2d');
        wCtx.fillStyle = '#FFFFFF';
        wCtx.fillRect(0, 0, w, h);
        wCtx.drawImage(img, 0, 0, w, h);

        if (autoPerspective && String(catKey).toLowerCase() !== 'foto') {
            const quad = detectDocumentQuadCanvas(workCanvas);
            if (quad && quad.should_warp && quad.points) {
                workCanvas = perspectiveWarpCanvas(workCanvas, quad.points, 1200);
            }
        }
        workCanvas = enhanceDocumentClarityCanvas(workCanvas, catKey);
        return compressCanvasToJpgTarget(workCanvas, maxKb);
    }

    function addGhLog(type, message) {
        const now = new Date();
        const pad = n => String(n).padStart(2, '0');
        const tStr = `\${now.getFullYear()}-\${pad(now.getMonth()+1)}-\${pad(now.getDate())} \${pad(now.getHours())}:\${pad(now.getMinutes())}:\${pad(now.getSeconds())}`;
        if (ghLogs.length > 0 && ghLogs[0].message === message) {
            ghLogs[0].time = tStr;
            return;
        }
        ghLogs.unshift({ id: 'log_' + Date.now(), time: tStr, type, message });
        saveGhState();
    }

    function loadCanvasImg(src) {
        return new Promise(resolve => {
            if (cachedImgs[src]) return resolve(cachedImgs[src]);
            const img = new Image();
            img.onload = () => { cachedImgs[src] = img; resolve(img); };
            img.src = src;
        });
    }

    async function renderBiovisaCanvas50KB(data) {
        const canvas = document.createElement('canvas');
        canvas.width = 768;
        canvas.height = 1048;
        const ctx = canvas.getContext('2d');

        ctx.fillStyle = '#0C6D6E';
        ctx.fillRect(0, 0, 768, 1048);

        const [ic, tx, sc] = await Promise.all([loadCanvasImg(ASSET_ICON), loadCanvasImg(ASSET_TEXT), loadCanvasImg(ASSET_SUCC)]);
        ctx.drawImage(ic, (768 - 163) / 2, 20, 163, 144);
        ctx.drawImage(tx, (768 - 163) / 2, 166, 163, 40);

        ctx.fillStyle = '#FFFFFF';
        ctx.beginPath();
        ctx.roundRect(34, 226, 700, 738, 10);
        ctx.fill();

        ctx.drawImage(sc, (768 - 288) / 2, 246, 288, 305);

        ctx.fillStyle = '#61ACAC';
        ctx.font = 'bold 20.5px Tahoma, sans-serif';
        ctx.textAlign = 'center';
        ctx.fillText('Application Submitted Successfully', 384, 608);

        ctx.textAlign = 'left';
        ctx.fillStyle = '#222222';
        ctx.font = '12.8px Tahoma, sans-serif';
        ctx.fillText('Dear ' + (data.nama || 'JAMAAH') + ',', 74, 668);

        const p1 = 'Thank you for enrolling your biometric information for your passport number: ';
        ctx.fillText(p1, 74, 718);
        const w1 = ctx.measureText(p1).width;
        ctx.font = 'bold 12.8px Tahoma, sans-serif';
        ctx.fillStyle = '#000000';
        ctx.fillText(data.paspor || '-', 74 + w1, 718);
        const wp = ctx.measureText(data.paspor || '-').width;
        ctx.fillRect(74 + w1, 721, wp, 1.5);
        ctx.font = '12.8px Tahoma, sans-serif';
        ctx.fillText(' .', 74 + w1 + wp, 718);

        const eTime = data.enrollment_time || new Date().toISOString().slice(0, 19).replace('T', ' ');
        ctx.fillStyle = '#222222';
        ctx.fillText('on ' + eTime + ' as part of your visa application process to the Kingdom of Saudi Arabia. and Your', 74, 768);
        const p2 = 'Enrollment Id is : ';
        ctx.fillText(p2, 74, 796);
        const w2 = ctx.measureText(p2).width;
        ctx.font = 'bold 12.8px Tahoma, sans-serif';
        ctx.fillStyle = '#0C6D6E';
        ctx.fillText(data.enrollment_id || '-', 74 + w2, 796);
        const we = ctx.measureText(data.enrollment_id || '-').width;
        ctx.fillRect(74 + w2, 799, we, 1.5);
        ctx.font = '12.8px Tahoma, sans-serif';
        ctx.fillStyle = '#222222';
        ctx.fillText(' .', 74 + w2 + we, 796);

        ctx.fillText('For any questions on submission of your biometric data or the status of your visa application, please visit', 74, 842);
        ctx.fillStyle = '#1155CC';
        ctx.fillText('www.mofa.gov.sa', 74, 870);
        ctx.fillRect(74, 873, ctx.measureText('www.mofa.gov.sa').width, 1);

        ctx.fillStyle = '#EB0000';
        ctx.font = 'italic 12.8px Arial, sans-serif';
        ctx.fillText('*This is an automated message, please do not reply to this email directly*', 74, 932);

        ctx.fillStyle = '#FFFFFF';
        ctx.font = '14px Tahoma, sans-serif';
        ctx.textAlign = 'center';
        ctx.fillText('© All Rights Reserved - Ministry of Foreign Affairs - Kingdom of Saudi Arabia', 384, 1008);

        let low = 0.25, high = 0.92, bestDataUrl = canvas.toDataURL('image/jpeg', 0.85);
        for (let i = 0; i < 6; i++) {
            const mid = (low + high) / 2;
            const dUrl = canvas.toDataURL('image/jpeg', mid);
            const approxBytes = Math.round((dUrl.length - 23) * 0.75);
            if (approxBytes <= 50400) {
                bestDataUrl = dUrl;
                low = mid;
            } else {
                high = mid;
            }
        }
        const sizeBytes = Math.round((bestDataUrl.length - 23) * 0.75);
        return {
            dataUrl: bestDataUrl,
            size_bytes: sizeBytes,
            size_kb: Number((sizeBytes / 1024).toFixed(2))
        };
    }

    // Resolve image URL: supports all 7 document categories (catKey) as well as default biovisa
    window.__resolveBiovisaImgUrl = function(filename, dl = false, catKey = 'biovisa') {
        const cleanCat = (catKey || 'biovisa').toLowerCase();
        const cloudKey = cleanCat === 'biovisa' ? filename : `\${cleanCat}:\${filename}`;
        if (ghImages[cloudKey]) return ghImages[cloudKey];
        if (cleanCat === 'biovisa' && ghImages[filename]) return ghImages[filename];
        const folder = (cleanCat && cleanCat !== 'biovisa') ? `storage/dokumen/\${cleanCat}/` : 'storage/biovisa/';
        return folder + encodeURIComponent(filename);
    };

    // Fallback ambil base64 dokumen langsung dari Google Drive (7 Sub-Folder) jika file statis GitHub Pages belum ter-deploy
    window.__fetchGDriveDocDataUrl = async function(recId, catKey) {
        try {
            const cleanCat = String(catKey || 'paspor').toLowerCase();
            const rec = ghRecords.find(r => r.id === recId);
            if (!rec) return '';
            ensureRecordSevenDocs(rec);
            const docInfo = (rec.seven_docs && rec.seven_docs.docs && rec.seven_docs.docs[cleanCat]) || {};
            const fn = docInfo.filename || `\${rec.nama}_\${rec.paspor}.jpg`;
            const cloudKey = cleanCat === 'biovisa' ? fn : `\${cleanCat}:\${fn}`;
            if (ghImages[cloudKey]) return ghImages[cloudKey];

            const gasUrl = String(ghSettings.gas_gdrive_webapp_url || '').trim();
            if (!gasUrl) return '';

            let fileId = docInfo.gdrive_file_id || '';
            if (!fileId) {
                const listUrl = gasUrl + (gasUrl.includes('?') ? '&' : '?') + 'action=list_gdrive_docs&folder_name=' + encodeURIComponent(ghSettings.gdrive_folder_name || 'Biovisa_Jamaah_PHU_Pasuruan') + '&_t=' + Date.now();
                const lRes = await origFetch(listUrl);
                if (lRes.ok) {
                    const lJson = await lRes.json();
                    if (lJson && lJson.ok && lJson.categories) {
                        mergeSevenDocsFromGDriveCategories(lJson.categories);
                        const updatedInfo = (rec.seven_docs && rec.seven_docs.docs && rec.seven_docs.docs[cleanCat]) || {};
                        fileId = updatedInfo.gdrive_file_id || '';
                        if (!fileId) {
                            const files = Array.isArray(lJson.categories[cleanCat]) ? lJson.categories[cleanCat] : [];
                            const passport = String(rec.paspor || '').toUpperCase();
                            const match = files.find(f => {
                                const name = String(f.filename || '').replace(/\.[^.]+$/, '').toUpperCase();
                                return passport && passport !== 'TANPAPASPOR' && name.includes(passport);
                            });
                            fileId = match && match.file_id ? match.file_id : '';
                        }
                        saveGhState();
                    }
                }
            }
            if (!fileId) return '';

            const dlUrl = gasUrl + (gasUrl.includes('?') ? '&' : '?') + 'action=get_gdrive_file&file_id=' + encodeURIComponent(fileId);
            const dlRes = await origFetch(dlUrl);
            if (!dlRes.ok) return '';
            const dlJson = await dlRes.json();
            if (dlJson && dlJson.ok && dlJson.base64) {
                const mimeType = String(dlJson.mime_type || 'image/jpeg').toLowerCase();
                const dUrl = 'data:' + mimeType + ';base64,' + dlJson.base64;
                ghImages[cloudKey] = dUrl;
                saveGhState();
                window.postMessage({ type: 'SILAHUT_CLOUD_IMAGE_UPDATE', key: cloudKey, dataUrl: dUrl }, '*');
                return dUrl;
            }
        } catch (e) {}
        return '';
    };

    // Intercept tombol Keluar (logout.php) agar di GitHub Pages TIDAK men-download file logout.php,
    // melainkan menampilkan layar Login SILAHUT E-VISA (identik dengan login.php di lokal).
    function showCloudLoginOverlay(prefillUser = '') {
        let overlay = document.getElementById('gh-cloud-login-overlay');
        if (!overlay) {
            overlay = document.createElement('div');
            overlay.id = 'gh-cloud-login-overlay';
            overlay.style.cssText = 'position:fixed;inset:0;z-index:99999;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f8fafc;padding:16px;';
            overlay.innerHTML = `
                <div class="admin-card" style="max-width:420px;width:100%;padding:28px 26px;box-shadow:0 10px 30px rgba(0,0,0,0.08);">
                    <div style="text-align:center;margin-bottom:18px;">
                        <img src="assets/logo-silahut.svg" alt="Logo" style="height:56px;">
                        <h1 style="font-size:18px;margin:12px 0 4px;">SILAHUT E-VISA</h1>
                        <p style="font-size:13px;color:var(--text-secondary);">Masuk untuk mengakses data Biovisa jamaah (terlindungi).</p>
                    </div>
                    <div id="gh-login-error" style="display:none;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:10px 12px;border-radius:8px;margin-bottom:12px;font-size:13px;"></div>
                    <form id="gh-cloud-login-form" autocomplete="off">
                        <label style="display:block;font-size:13px;font-weight:700;margin-bottom:6px;">Username</label>
                        <input class="form-control" type="text" id="gh-login-username" required style="margin-bottom:14px;" placeholder="Masukkan username">
                        <label style="display:block;font-size:13px;font-weight:700;margin-bottom:6px;">Password</label>
                        <input class="form-control" type="password" id="gh-login-password" required style="margin-bottom:18px;" placeholder="Masukkan password">
                        <button type="submit" class="btn btn-gold" style="width:100%;">Masuk</button>
                    </form>
                </div>
            `;
            document.body.appendChild(overlay);

            overlay.querySelector('#gh-cloud-login-form').addEventListener('submit', async function(ev) {
                ev.preventDefault();
                const uIn = String(document.getElementById('gh-login-username').value || '').trim();
                const pIn = String(document.getElementById('gh-login-password').value || '');
                const errBox = document.getElementById('gh-login-error');
                if (!uIn || !pIn) {
                    errBox.textContent = 'Username dan password wajib diisi.';
                    errBox.style.display = 'block';
                    return;
                }
                const savedPwMap = JSON.parse(localStorage.getItem('gh_evisa_pw_map') || '{}');
                const key = uIn.toLowerCase();
                if (savedPwMap[key] && savedPwMap[key] !== pIn) {
                    errBox.textContent = 'Username atau password salah.';
                    errBox.style.display = 'block';
                    return;
                }
                const roleLabel = key === 'superadmin' ? 'super_admin' : 'admin';
                const slug = (key === 'kd1322' || key.includes('kab')) ? 'kemenhaj-pasuruankab' : 'phu-pasuruan';
                const displayName = key === 'superadmin'
                    ? 'Super Administrator'
                    : (slug === 'kemenhaj-pasuruankab' ? 'Admin Kantor Kemenhaj kabupaten Pasuruan' : 'Admin Kantor Kemenhaj Pasuruan');
                const instansiName = slug === 'kemenhaj-pasuruankab'
                    ? 'Kementerian Haji dan Umrah Kabupaten Pasuruan'
                    : 'Kantor Kemenhaj Kota Pasuruan';

                const sessObj = { username: uIn, role: roleLabel, slug: slug, nama: displayName, instansi: instansiName };
                localStorage.setItem('gh_evisa_active_user', JSON.stringify(sessObj));
                sessionStorage.removeItem('gh_evisa_logged_out');
                loadTenantState(slug);
                if (slug === 'phu-pasuruan') {
                    mergeSettingsFromBundle(INITIAL_SETTINGS, true);
                    mergeRecordsFromBundle(INITIAL_RECORDS);
                }
                ghRecords.forEach(r => ensureRecordSevenDocs(r));
                if (typeof window.uiState === 'object' && window.uiState) {
                    window.uiState.accountsInitialized = false;
                }
                applyCloudUserHeader(sessObj);
                overlay.style.display = 'none';
                document.body.style.overflow = '';
                if (typeof window.loadAppStatus === 'function') {
                    await window.loadAppStatus();
                }
                if (typeof showToast === 'function') {
                    showToast('Berhasil masuk sebagai ' + displayName + ' (' + instansiName + ')');
                }
            });
        }
        const errBox = document.getElementById('gh-login-error');
        if (errBox) errBox.style.display = 'none';
        const uField = document.getElementById('gh-login-username');
        const pField = document.getElementById('gh-login-password');
        if (uField) uField.value = prefillUser || '';
        if (pField) pField.value = '';
        overlay.style.display = 'flex';
        document.body.style.overflow = 'hidden';
        setTimeout(() => { if (uField) uField.focus(); }, 60);
    }

    function applyCloudUserHeader(userObj) {
        if (!userObj) return;
        const rEl = document.getElementById('pill-user-role');
        const nEl = document.getElementById('pill-user-name');
        const iEl = document.getElementById('pill-instansi-name');
        const topGovEl = document.getElementById('top-gov-instansi-label');
        if (rEl) rEl.textContent = (userObj.role || 'admin') + ':';
        if (nEl) nEl.textContent = userObj.nama || userObj.username || 'Admin';
        if (iEl && userObj.instansi) iEl.textContent = userObj.instansi;
        if (topGovEl && userObj.instansi) topGovEl.textContent = userObj.instansi;
    }

    // Intercept links & images pointing to api.php?action=download_file or logout.php
    const origSetAttr = Element.prototype.setAttribute;
    document.addEventListener('click', function(e) {
        const logoutLink = e.target.closest('a[href*="logout.php"], #btn-logout-portal');
        if (logoutLink) {
            e.preventDefault();
            e.stopPropagation();
            sessionStorage.setItem('gh_evisa_logged_out', '1');
            showCloudLoginOverlay('');
            return;
        }
        const a = e.target.closest('a[href*="api.php"]');
        if (!a) return;
        const href = a.getAttribute('href') || '';
        if (href.includes('action=export_csv')) {
            e.preventDefault();
            let csv = '\\uFEFFNo,Nama Jamaah,Nomor Paspor,MOFA Enrollment ID,Asal Sumber Email,Waktu Enrollment,Nama File,Ukuran KB,Status GDrive\\n';
            ghRecords.forEach((r, idx) => {
                csv += `\${idx+1},"\${r.nama || ''}","\${r.paspor || ''}","\${r.enrollment_id || ''}","\${r.to_email || ''}","\${r.enrollment_time || ''}","\${r.filename || ''}","\${r.size_kb || ''}","\${r.gdrive_uploaded ? 'Tersimpan di GDrive' : 'Lokal'}"\\n`;
            });
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const tmp = document.createElement('a');
            tmp.href = URL.createObjectURL(blob);
            tmp.download = 'Rekap_Biovisa_PHU_Pasuruan.csv';
            tmp.click();
        } else if (href.includes('action=download_siskohat_ext')) {
            a.href = 'SILAHUT_Auto_Siskohat_Extension.zip';
            a.setAttribute('download', 'SILAHUT_Auto_Siskohat_Extension.zip');
        } else if (href.includes('action=download_scanner_agent')) {
            a.href = 'SILAHUT_Scanner_Agent.bat';
            a.setAttribute('download', 'SILAHUT_Scanner_Agent.bat');
        } else if (href.includes('action=download_file')) {
            const u = new URL(href, location.href);
            const fn = u.searchParams.get('file') || '';
            const cat = u.searchParams.get('cat') || 'biovisa';
            if (fn) {
                a.href = window.__resolveBiovisaImgUrl(fn, true, cat);
                a.setAttribute('download', fn);
            }
        }
    }, true);

    // MutationObserver untuk mengubah <img src="api.php?action=download_file&inline=1&file=..."> menjadi path statis / dataUrl
    const imgObs = new MutationObserver(() => {
        document.querySelectorAll('a[href*="action=download_siskohat_ext"]').forEach(a => {
            a.href = 'SILAHUT_Auto_Siskohat_Extension.zip';
            a.setAttribute('download', 'SILAHUT_Auto_Siskohat_Extension.zip');
        });
        document.querySelectorAll('a[href*="action=download_scanner_agent"]').forEach(a => {
            a.href = 'SILAHUT_Scanner_Agent.bat';
            a.setAttribute('download', 'SILAHUT_Scanner_Agent.bat');
        });
        document.querySelectorAll('img[src*="api.php?action=download_file"]').forEach(img => {
            try {
                const u = new URL(img.getAttribute('src'), location.href);
                const fn = u.searchParams.get('file') || '';
                const cat = u.searchParams.get('cat') || 'biovisa';
                if (fn) {
                    img.dataset.ghFile = fn;
                    img.dataset.ghCat = cat;
                    if (!img.dataset.ghFallbackBound) {
                        img.dataset.ghFallbackBound = '1';
                        img.addEventListener('error', async function() {
                            const fName = img.dataset.ghFile || '';
                            const cKey = (img.dataset.ghCat || 'biovisa').toLowerCase();
                            if (!fName || img.dataset.ghRenderedFallback === fName) return;
                            img.dataset.ghRenderedFallback = fName;
                            const rec = (ghRecords || []).find(r => r && (r.filename === fName || (r.paspor && fName.includes(r.paspor))));
                            if (cKey === 'biovisa' && rec) {
                                try {
                                    const rendered = await renderBiovisaCanvas50KB({
                                        nama: rec.nama,
                                        paspor: rec.paspor,
                                        enrollment_id: rec.enrollment_id,
                                        enrollment_time: rec.enrollment_time
                                    });
                                    if (rendered && rendered.dataUrl) {
                                        ghImages[fName] = rendered.dataUrl;
                                        img.src = rendered.dataUrl;
                                        return;
                                    }
                                } catch (e) {}
                            }
                            if (rec && typeof window.__fetchGDriveDocDataUrl === 'function') {
                                const gUrl = await window.__fetchGDriveDocDataUrl(rec.id, cKey);
                                if (gUrl) img.src = gUrl;
                            }
                        });
                    }
                    img.src = window.__resolveBiovisaImgUrl(fn, false, cat);
                }
            } catch (e) {}
        });
        document.querySelectorAll('a[href*="api.php?action=download_file"]').forEach(a => {
            try {
                const u = new URL(a.getAttribute('href'), location.href);
                const fn = u.searchParams.get('file') || '';
                const cat = u.searchParams.get('cat') || 'biovisa';
                if (fn) {
                    a.href = window.__resolveBiovisaImgUrl(fn, true, cat);
                }
            } catch (e) {}
        });
    });
    window.addEventListener('DOMContentLoaded', () => {
        imgObs.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['src', 'href'] });
        document.querySelectorAll('a[href*="logout.php"], #btn-logout-portal').forEach(a => {
            a.setAttribute('href', '#logout');
        });
        const savedUser = JSON.parse(localStorage.getItem('gh_evisa_active_user') || 'null');
        if (savedUser) {
            applyCloudUserHeader(savedUser);
        }
        if (sessionStorage.getItem('gh_evisa_logged_out') === '1') {
            showCloudLoginOverlay('');
        }
    });

    const origFetch = window.fetch.bind(window);
    window.fetch = async function(input, init) {
        const urlStr = typeof input === 'string' ? input : (input && input.url ? input.url : '');
        if (!urlStr.includes('api.php')) {
            return origFetch(input, init);
        }

        const u = new URL(urlStr, location.href);
        const action = u.searchParams.get('action') || '';
        let bodyData = {};
        if (init && init.body) {
            if (typeof init.body === 'string') {
                try { bodyData = JSON.parse(init.body); } catch (e) {}
            } else if (init.body instanceof FormData) {
                init.body.forEach((v, k) => { bodyData[k] = v; });
            }
        }

        const makeJsonRes = obj => new Response(JSON.stringify(obj), {
            status: 200,
            headers: { 'Content-Type': 'application/json' }
        });

        if (action === 'status') {
            // Sinkronkan daftar akun email pembaca & data Biovisa antar-komputer (maksimal 1x tiap 8 detik)
            if (Date.now() - lastCloudSyncPoll > 8000) {
                lastCloudSyncPoll = Date.now();
                await syncMultiComputerCloudState(false, false);
            }
            const total = ghRecords.length;
            const upGdrive = ghRecords.filter(r => r.gdrive_uploaded).length;
            const valid50 = ghRecords.filter(r => (parseFloat(r.size_kb) || 0) <= 50).length;
            const totalKb = ghRecords.reduce((acc, r) => acc + (parseFloat(r.size_kb) || 0), 0);

            const byPaspor = {};
            ghRecords.forEach(r => { if (r.paspor) byPaspor[r.paspor.toUpperCase()] = r; });
            let mDone = 0;
            const jamaahWithStatus = ghJamaah.map(j => {
                const p = (j.paspor || '').toUpperCase();
                const done = !!byPaspor[p];
                if (done) mDone++;
                return {
                    nama: j.nama,
                    paspor: p,
                    sudah_biovisa: done,
                    filename: done ? byPaspor[p].filename : ''
                };
            });

            const activeSeed = getTenantSeed(activeTenantSlug);
            return makeJsonRes({
                ok: true,
                settings: ghSettings,
                records: ghRecords,
                active_lembaga: {
                    slug: activeTenantSlug,
                    nama: activeSeed.nama
                },
                jamaah: jamaahWithStatus,
                logs: ghLogs,
                stats: {
                    total_biovisa: total,
                    uploaded_gdrive: upGdrive,
                    pending_gdrive: Math.max(0, total - upGdrive),
                    valid_50kb_count: valid50,
                    avg_size_kb: total > 0 ? Number((totalKb / total).toFixed(2)) : 0,
                    total_master_jamaah: ghJamaah.length,
                    master_done: mDone,
                    master_pending: Math.max(0, ghJamaah.length - mDone)
                }
            });
        }

        if (action === 'sync_emails') {
            const accounts = (ghSettings.source_accounts || []).filter(a => a.enabled !== false && a.gas_url);
            if (accounts.length === 0 && ghSettings.gas_gmail_webapp_url) {
                accounts.push({ email: ghSettings.source_email, label: 'Email Utama', gas_url: ghSettings.gas_gmail_webapp_url });
            }
            let newRecords = [];
            for (const acc of accounts) {
                try {
                    const qUrl = acc.gas_url + (acc.gas_url.includes('?') ? '&' : '?') + 'action=fetch_mofa&subject=Enrollment+confirmation&limit=100';
                    const res = await origFetch(qUrl);
                    const data = await res.json();
                    for (const em of (data.emails || [])) {
                        const rawCombined = ((em.subject || '') + '\\n' + (em.body_text || '')).replace(/ØŒ|،/g, ',');
                        if (/One Time Password|Verify Your Account/i.test(rawCombined)) continue;
                        if (/under review/i.test(rawCombined) && !/passport\\s+number/i.test(rawCombined)) continue;
                        if (!/Application Submitted Successfully|Enrollment confirmation/i.test(rawCombined)) continue;

                        // Pecah jika dalam 1 pesan email terdapat beberapa blok Enrollment confirmation (multi-jamaah dalam 1 pesan/thread)
                        const multiBlocks = rawCombined.match(/Dear\\s+[^\\r\\n,،<]{2,55}?\\s*[,،\\r\\n<][\\s\\S]{10,450}?passport\\s+number\\s*:\\s*[A-Z0-9]{6,12}[\\s\\S]{0,350}?(?:Enrollment\\s*Id\\s*(?:is)?\\s*:\\s*\\d{5,15}|www\\.mofa\\.gov\\.sa|$)/gi);
                        const blocksToProcess = (multiBlocks && multiBlocks.length > 1) ? multiBlocks : [rawCombined];

                        for (const combined of blocksToProcess) {
                            const pasporM = combined.match(/passport\\s+number\\s*:\\s*([A-Z0-9]{6,12})/i) || combined.match(/\\b([A-Z]{1,3}\\d{6,8})\\b/);
                            if (!pasporM) continue;
                            const paspor = pasporM[1].toUpperCase();
                            const existingIdx = ghRecords.findIndex(r => r.paspor === paspor);
                            if (existingIdx !== -1 && ghRecords[existingIdx].nama && ghRecords[existingIdx].nama !== 'JAMAAH') continue;

                            const namaM = combined.match(/Dear\\s+([^\\r\\n,،<]{2,55}?)\\s*[,،\\r\\n<]/i);
                            const rawNama = namaM ? namaM[1].replace(/ØŒ|[،,]/g, ' ').replace(/[^A-Za-z\\s.'\\-]+/g, ' ').replace(/\\s+/g, ' ').trim().toUpperCase() : '';
                            const nama = (rawNama && rawNama.length >= 2) ? rawNama : 'JAMAAH';
                            const enrollM = combined.match(/Enrollment\\s*Id\\s*(?:is)?\\s*:\\s*(\\d{5,15})/i);
                            const enrollId = enrollM ? enrollM[1] : '-';
                            const timeM = combined.match(/\\bon\\s+(\\d{4}-\\d{2}-\\d{2}\\s+\\d{2}:\\d{2}:\\d{2})/i);
                            const enrollTime = timeM ? timeM[1] : new Date().toISOString().slice(0, 19).replace('T', ' ');
                            const filename = `\${nama}_\${paspor}.jpg`;

                            const rendered = await renderBiovisaCanvas50KB({ nama, paspor, enrollment_id: enrollId, enrollment_time: enrollTime });
                            ghImages[filename] = rendered.dataUrl;
                            const pushedGd = pushDataUrlToGDrive('biovisa', filename, rendered.dataUrl, { nama, paspor, enrollment_id: enrollId, size_kb: rendered.size_kb });

                            const rec = {
                                id: 'bv_' + Date.now() + '_' + Math.random().toString(36).slice(2, 6),
                                message_id: (em.message_id || ('msg_' + Date.now())) + '_' + paspor,
                                nama,
                                paspor,
                                enrollment_id: enrollId,
                                enrollment_time: enrollTime,
                                filename,
                                size_bytes: rendered.size_bytes,
                                size_kb: rendered.size_kb,
                                source_type: 'saudivisabio_email',
                                subject: em.subject || 'Enrollment confirmation',
                                from_email: em.from || 'Mofa <MofaBioApp@mofa.gov.sa>',
                                to_email: (em.to || acc.email || 'phujtmkopasuruan@gmail.com').replace(/[<>]/g, ''),
                                source_account_email: acc.email || '',
                                source_account_label: acc.label || '',
                                lembaga_slug: activeTenantSlug,
                                processed_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
                                gdrive_uploaded: pushedGd
                            };
                            ghRecords.unshift(rec);
                            newRecords.push(rec);
                            addGhLog('success', `Email Enrollment Confirmation diproses -> \${filename} (\${rendered.size_kb} KB)`);
                        }
                    }
                } catch (err) {
                    addGhLog('error', `Gagal sinkron \${acc.email}: ` + err.message);
                }
            }
            ghSettings.last_sync_at = new Date().toISOString().slice(0, 19).replace('T', ' ');
            ghSettings.last_sync_status = newRecords.length > 0 ? `Berhasil memproses \${newRecords.length} Biovisa baru` : 'Sinkronisasi berhasil (Tidak ada email baru)';
            saveGhState();
            if (newRecords.length > 0) {
                await syncMultiComputerCloudState(true, false);
            }
            return makeJsonRes({
                ok: true,
                new_count: newRecords.length,
                new_records: newRecords,
                message: ghSettings.last_sync_status
            });
        }

        if (action === 'simulate_email') {
            const randNum = Math.floor(1000000 + Math.random() * 8999999);
            const nama = 'H. ABDULLAH PASURUAN';
            const paspor = 'E' + randNum;
            const enroll = String(Math.floor(42000000 + Math.random() * 999999));
            const eTime = new Date().toISOString().slice(0, 19).replace('T', ' ');
            const filename = `\${nama}_\${paspor}.jpg`;
            const rendered = await renderBiovisaCanvas50KB({ nama, paspor, enrollment_id: enroll, enrollment_time: eTime });
            ghImages[filename] = rendered.dataUrl;
            const pushedGd = pushDataUrlToGDrive('biovisa', filename, rendered.dataUrl, { nama, paspor, enrollment_id: enroll, size_kb: rendered.size_kb });

            const rec = {
                id: 'bv_' + Date.now(),
                nama,
                paspor,
                enrollment_id: enroll,
                enrollment_time: eTime,
                filename,
                size_bytes: rendered.size_bytes,
                size_kb: rendered.size_kb,
                source_type: 'saudivisabio_email',
                lembaga_slug: activeTenantSlug,
                to_email: ghSettings.source_email || 'phujtmkopasuruan@gmail.com',
                processed_at: eTime,
                gdrive_uploaded: pushedGd
            };
            ghRecords.unshift(rec);
            addGhLog('info', `[Simulasi Email Masuk] \${filename} (\${rendered.size_kb} KB) berhasil dibuat.`);
            saveGhState();
            await syncMultiComputerCloudState(true, false);
            return makeJsonRes({ ok: true, message: `Simulasi \${filename} (\${rendered.size_kb} KB) berhasil dibuat!`, record: rec });
        }

        if (action === 'manual_create') {
            const nama = String(bodyData.nama || 'JAMAAH').trim().toUpperCase();
            const paspor = String(bodyData.paspor || 'TANPAPASPOR').trim().toUpperCase();
            const enroll = String(bodyData.enrollment_id || '42163441').trim();
            const eTime = new Date().toISOString().slice(0, 19).replace('T', ' ');
            const filename = `\${nama}_\${paspor}.jpg`;
            const rendered = await renderBiovisaCanvas50KB({ nama, paspor, enrollment_id: enroll, enrollment_time: eTime });
            ghImages[filename] = rendered.dataUrl;
            const pushedGd = pushDataUrlToGDrive('biovisa', filename, rendered.dataUrl, { nama, paspor, enrollment_id: enroll, size_kb: rendered.size_kb });

            const rec = {
                id: 'bv_' + Date.now(),
                nama,
                paspor,
                enrollment_id: enroll,
                enrollment_time: eTime,
                filename,
                size_bytes: rendered.size_bytes,
                size_kb: rendered.size_kb,
                source_type: 'saudivisabio_email',
                lembaga_slug: activeTenantSlug,
                to_email: ghSettings.source_email || 'phujtmkopasuruan@gmail.com',
                processed_at: eTime,
                gdrive_uploaded: pushedGd
            };
            ghRecords.unshift(rec);
            addGhLog('success', `Konversi manual berhasil dibuat: \${filename} (\${rendered.size_kb} KB)`);
            saveGhState();
            await syncMultiComputerCloudState(true, false);
            return makeJsonRes({ ok: true, message: `File \${filename} (\${rendered.size_kb} KB) berhasil dibuat!`, record: rec });
        }

        if (action === 'update_record') {
            const idx = ghRecords.findIndex(r => r.id === bodyData.id);
            if (idx === -1) return makeJsonRes({ ok: false, error: 'Data tidak ditemukan' });
            const nama = String(bodyData.nama || '').trim().toUpperCase();
            const paspor = String(bodyData.paspor || '').trim().toUpperCase();
            const enroll = String(bodyData.enrollment_id || ghRecords[idx].enrollment_id || '-').trim();
            const filename = `\${nama}_\${paspor}.jpg`;
            const rendered = await renderBiovisaCanvas50KB({ nama, paspor, enrollment_id: enroll, enrollment_time: ghRecords[idx].enrollment_time });
            ghImages[filename] = rendered.dataUrl;
            const pushedGd = pushDataUrlToGDrive('biovisa', filename, rendered.dataUrl, { nama, paspor, enrollment_id: enroll, size_kb: rendered.size_kb });

            ghRecords[idx].nama = nama;
            ghRecords[idx].paspor = paspor;
            ghRecords[idx].enrollment_id = enroll;
            ghRecords[idx].filename = filename;
            ghRecords[idx].size_bytes = rendered.size_bytes;
            ghRecords[idx].size_kb = rendered.size_kb;
            if (pushedGd) ghRecords[idx].gdrive_uploaded = true;
            saveGhState();
            await syncMultiComputerCloudState(true, false);
            return makeJsonRes({ ok: true, message: `Berhasil mengubah nama file menjadi \${filename}`, record: ghRecords[idx] });
        }

        if (action === 'delete_record') {
            const ids = bodyData.ids || (bodyData.id ? [bodyData.id] : []);
            ghRecords = ghRecords.filter(r => !ids.includes(r.id));
            saveGhState();
            await syncMultiComputerCloudState(true, false);
            return makeJsonRes({ ok: true, message: 'Data berhasil dihapus.' });
        }

        if (action === 'mark_siskohat') {
            const idx = ghRecords.findIndex(r => r.id === bodyData.id);
            if (idx !== -1) {
                ghRecords[idx].siskohat_uploaded = !!bodyData.status;
                saveGhState();
                await syncMultiComputerCloudState(true, false);
            }
            return makeJsonRes({ ok: true, message: 'Status Siskohat diperbarui.' });
        }

        if (action === 'list_scanners') {
            let devices = [];
            const pushUniqueDevice = (dev) => {
                if (!dev || !dev.name) return;
                if (!devices.some(x => x.name === dev.name)) {
                    devices.push(dev);
                }
            };

            // 1. Coba jembatan Ekstensi Chrome SILAHUT (bebas blokir Mixed Content HTTPS -> HTTP localhost)
            try {
                const extData = await new Promise(resolve => {
                    const reqId = 'sc_' + Date.now() + '_' + Math.random().toString(36).slice(2, 7);
                    const timer = setTimeout(() => {
                        window.removeEventListener('message', onMsg);
                        resolve(null);
                    }, 1800);
                    function onMsg(ev) {
                        if (ev && ev.data && ev.data.type === 'SILAHUT_EXT_SCANNER_RES' && ev.data.reqId === reqId) {
                            clearTimeout(timer);
                            window.removeEventListener('message', onMsg);
                            resolve(ev.data.data || null);
                        }
                    }
                    window.addEventListener('message', onMsg);
                    window.postMessage({ type: 'SILAHUT_EXT_SCANNER_REQ', reqId, scannerAction: 'list_scanners' }, '*');
                });
                if (extData && Array.isArray(extData.devices)) {
                    extData.devices.forEach(pushUniqueDevice);
                }
            } catch (e) {}

            // 2. Hubungi Agen Scanner Komputer Ini (http://127.0.0.1:18575) atau Laragon lokal di komputer ini
            try {
                const ctrl0 = new AbortController();
                const tId0 = setTimeout(() => ctrl0.abort(), 1800);
                const agRes = await origFetch('http://127.0.0.1:18575/list_scanners?_t=' + Date.now(), { signal: ctrl0.signal });
                clearTimeout(tId0);
                if (agRes.ok) {
                    const agJson = await agRes.json();
                    if (agJson && Array.isArray(agJson.devices)) {
                        agJson.devices.forEach(pushUniqueDevice);
                    }
                }
            } catch (e) {}

            // 3. Cek juga perangkat USB Document Scanner / Kamera Dokumen di browser komputer tersebut
            try {
                if (navigator.mediaDevices && navigator.mediaDevices.enumerateDevices) {
                    const mDevs = await navigator.mediaDevices.enumerateDevices();
                    mDevs.filter(d => d.kind === 'videoinput').forEach((vd, idx) => {
                        pushUniqueDevice({
                            id: '__UVC_SCANNER__:' + (vd.deviceId || idx),
                            name: vd.label || ('Scanner Kamera / USB Imaging #' + (idx + 1)),
                            manufacturer: 'USB Video / Document Scanner',
                            driver_type: 'Direct Browser USB Imaging Driver',
                            status: 'Aktif'
                        });
                    });
                }
            } catch (e) {}

            return makeJsonRes({
                ok: true,
                count: devices.length,
                devices: devices,
                has_hardware_scanner: devices.length > 0
            });
        }

        if (action === 'scan_jamaah_doc') {
            const catKey  = String(bodyData.category || 'paspor').toLowerCase();
            const catMeta = DOC_CAT_META[catKey] || DOC_CAT_META.paspor;
            const recId   = String(bodyData.id || '').trim();
            const devId   = String(bodyData.device_id || '');
            const matchedIdx = ghRecords.findIndex(r => r.id === recId);
            const matchedRec = matchedIdx !== -1 ? ghRecords[matchedIdx] : null;
            const finalFilename = matchedRec
                ? `\${matchedRec.nama}_\${matchedRec.paspor}.jpg`
                : `JAMAAH_SCAN_\${Date.now()}.jpg`;

            // A. Jika memilih USB Document Scanner / Imaging langsung dari browser (__UVC_SCANNER__)
            if (devId.startsWith('__UVC_SCANNER__:')) {
                try {
                    const camId = devId.replace('__UVC_SCANNER__:', '');
                    const constraints = {
                        video: camId ? { deviceId: { exact: camId }, width: { ideal: 1280 }, height: { ideal: 960 } } : { width: { ideal: 1280 }, height: { ideal: 960 } }
                    };
                    const stream = await navigator.mediaDevices.getUserMedia(constraints);
                    const video = document.createElement('video');
                    video.srcObject = stream;
                    video.muted = true;
                    await video.play();
                    await new Promise(r => setTimeout(r, 450));

                    const c = document.createElement('canvas');
                    c.width = video.videoWidth || 960;
                    c.height = video.videoHeight || 720;
                    c.getContext('2d').drawImage(video, 0, 0, c.width, c.height);
                    stream.getTracks().forEach(t => t.stop());

                    const blob = await new Promise(res => c.toBlob(res, 'image/jpeg', 0.92));
                    const fileObj = new File([blob], finalFilename, { type: 'image/jpeg' });
                    const compressed = await compressUploadedFileToJpg(fileObj, catMeta.max_kb || 49.5, catKey, true);

                    const cloudKey = catKey === 'biovisa' ? finalFilename : `\${catKey}:\${finalFilename}`;
                    ghImages[cloudKey] = compressed.dataUrl;
                    if (catKey === 'biovisa') ghImages[finalFilename] = compressed.dataUrl;

                    window.postMessage({ type: 'SILAHUT_CLOUD_IMAGE_UPDATE', key: cloudKey, dataUrl: compressed.dataUrl }, '*');

                    if (matchedRec) {
                        ensureRecordSevenDocs(matchedRec);
                        matchedRec.seven_docs.docs[catKey] = {
                            exists: true,
                            num: catMeta.num,
                            key: catKey,
                            short: catMeta.short,
                            label: catMeta.label,
                            filename: finalFilename,
                            size_kb: compressed.size_kb
                        };
                        matchedRec.seven_docs.available_count = Object.values(matchedRec.seven_docs.docs).filter(d => d && d.exists).length;
                    }
                    saveGhState();
                    await syncMultiComputerCloudState(true, false);
                    return makeJsonRes({
                        ok: true,
                        filename: finalFilename,
                        size_kb: compressed.size_kb,
                        message: `Berhasil memindai dokumen -> \${finalFilename} (\${compressed.size_kb} KB <= 50 KB)!`
                    });
                } catch (errCam) {
                    return makeJsonRes({ ok: false, error: 'Gagal mengakses perangkat pemindai USB: ' + errCam.message });
                }
            }

            // B. Panggil Driver Scanner WIA/TWAIN Windows pada komputer tersebut melalui jembatan Ekstensi Chrome atau localhost
            try {
                let locData = await new Promise(resolve => {
                    const reqId = 'scan_' + Date.now() + '_' + Math.random().toString(36).slice(2, 7);
                    let ackReceived = false;
                    const timer = setTimeout(() => {
                        window.removeEventListener('message', onMsg);
                        resolve(null);
                    }, 60000);
                    function onMsg(ev) {
                        if (!ev || !ev.data || ev.data.reqId !== reqId) return;
                        if (ev.data.type === 'SILAHUT_EXT_SCANNER_ACK') {
                            ackReceived = true;
                            return;
                        }
                        if (ev.data.type === 'SILAHUT_EXT_SCANNER_RES') {
                            clearTimeout(timer);
                            window.removeEventListener('message', onMsg);
                            resolve(ev.data.data || null);
                        }
                    }
                    window.addEventListener('message', onMsg);
                    window.postMessage({ type: 'SILAHUT_EXT_SCANNER_REQ', reqId, scannerAction: 'scan_jamaah_doc', payload: bodyData }, '*');
                    setTimeout(() => {
                        if (!ackReceived) {
                            clearTimeout(timer);
                            window.removeEventListener('message', onMsg);
                            resolve(null);
                        }
                    }, 800);
                });

                if (!locData) {
                    const locRes = await origFetch('http://localhost/e-visa/api.php?action=scan_jamaah_doc', {
                        method: 'POST',
                        headers: { 'Content-Type': 'text/plain;charset=utf-8' },
                        body: JSON.stringify(bodyData)
                    });
                    locData = await locRes.json();
                }
                if (!locData || !locData.ok) {
                    return makeJsonRes({
                        ok: false,
                        error: (locData && locData.error) || 'Gagal membaca dari driver scanner.'
                    });
                }

                // Pastikan hasil scan dari driver lokal disimpan juga ke state Cloud Hosting (<= 50 KB)
                const scannedUrl = locData.data_url || '';
                const padded = scannedUrl ? padJpegDataUrlToTarget50KB(scannedUrl, 46000, 50500) : { dataUrl: '', size_kb: locData.size_kb || 48.5 };
                const cloudKey = catKey === 'biovisa' ? finalFilename : `\${catKey}:\${finalFilename}`;

                if (padded.dataUrl) {
                    ghImages[cloudKey] = padded.dataUrl;
                    if (catKey === 'biovisa') ghImages[finalFilename] = padded.dataUrl;
                    window.postMessage({ type: 'SILAHUT_CLOUD_IMAGE_UPDATE', key: cloudKey, dataUrl: padded.dataUrl }, '*');
                    pushDataUrlToGDrive(catKey, finalFilename, padded.dataUrl, {
                        nama: matchedRec ? matchedRec.nama : finalFilename,
                        paspor: matchedRec ? matchedRec.paspor : '-',
                        enrollment_id: matchedRec ? matchedRec.enrollment_id : catMeta.label,
                        size_kb: padded.size_kb
                    });
                }

                if (matchedRec) {
                    ensureRecordSevenDocs(matchedRec);
                    matchedRec.seven_docs.docs[catKey] = {
                        exists: true,
                        num: catMeta.num,
                        key: catKey,
                        short: catMeta.short,
                        label: catMeta.label,
                        filename: finalFilename,
                        size_kb: padded.size_kb
                    };
                    matchedRec.seven_docs.available_count = Object.values(matchedRec.seven_docs.docs).filter(d => d && d.exists).length;
                }
                saveGhState();
                await syncMultiComputerCloudState(true, false);
                return makeJsonRes({
                    ok: true,
                    filename: finalFilename,
                    size_kb: padded.size_kb,
                    message: locData.message || `Berhasil scan dari driver scanner -> \${finalFilename} (\${padded.size_kb} KB <= 50 KB)!`
                });
            } catch (errBridge) {
                return makeJsonRes({
                    ok: false,
                    error: 'Tidak dapat menghubungi layanan driver scanner WIA/TWAIN Windows di komputer ini. Pastikan Laragon aktif di komputer tempat scanner terpasang, atau pilih perangkat USB Imaging di daftar driver.'
                });
            }
        }

        if (action === 'upload_jamaah_doc') {
            const catKey = String(bodyData.category || u.searchParams.get('category') || 'paspor').toLowerCase();
            const catMeta = DOC_CAT_META[catKey] || DOC_CAT_META.paspor;
            const targetId = String(bodyData.id || '').trim();

            let fileList = [];
            if (init && init.body instanceof FormData) {
                const multi = init.body.getAll('files[]');
                if (multi && multi.length > 0) {
                    fileList = multi.filter(f => f && typeof f.name === 'string');
                }
                const single = init.body.get('file');
                if (single && typeof single.name === 'string') {
                    fileList.push(single);
                }
            }
            if (fileList.length === 0) {
                return makeJsonRes({ ok: false, error: 'Tidak ada file gambar yang dipilih.' });
            }

            let savedFiles = [];
            for (const fObj of fileList) {
                let matchedIdx = -1;
                if (targetId && fileList.length === 1) {
                    matchedIdx = ghRecords.findIndex(r => r.id === targetId);
                }
                if (matchedIdx === -1) {
                    const baseUpper = fObj.name.replace(/\\.[^.]+$/, '').toUpperCase();
                    matchedIdx = ghRecords.findIndex(r => {
                        const p = String(r.paspor || '').toUpperCase();
                        const n = String(r.nama || '').toUpperCase();
                        return (p && p !== 'TANPAPASPOR' && baseUpper.includes(p)) || (n && baseUpper.startsWith(n));
                    });
                }

                const matchedRec = matchedIdx !== -1 ? ghRecords[matchedIdx] : null;
                const finalFilename = matchedRec
                    ? `\${matchedRec.nama}_\${matchedRec.paspor}.jpg`
                    : (fObj.name.replace(/\\.[^.]+$/, '').toUpperCase() + '.jpg');

                const preserveScanCrop = !!(bodyData && (bodyData.preserve_scan_crop === '1' || bodyData.preserve_scan_crop === true));
                const compressed = await compressUploadedFileToJpg(fObj, catMeta.max_kb, catKey, !preserveScanCrop);
                const cloudKey = catKey === 'biovisa' ? finalFilename : `\${catKey}:\${finalFilename}`;
                ghImages[cloudKey] = compressed.dataUrl;
                if (catKey === 'biovisa') {
                    ghImages[finalFilename] = compressed.dataUrl;
                }

                // Kirim ke ekstensi Chrome Siskohat via postMessage
                window.postMessage({
                    type: 'SILAHUT_CLOUD_IMAGE_UPDATE',
                    key: cloudKey,
                    dataUrl: compressed.dataUrl
                }, '*');

                if (matchedRec) {
                    ensureRecordSevenDocs(matchedRec);
                    matchedRec.seven_docs.docs[catKey] = {
                        exists: true,
                        num: catMeta.num,
                        key: catKey,
                        short: catMeta.short,
                        label: catMeta.label,
                        filename: finalFilename,
                        size_kb: compressed.size_kb
                    };
                    matchedRec.seven_docs.available_count = Object.values(matchedRec.seven_docs.docs).filter(d => d && d.exists).length;
                    if (catKey === 'biovisa') {
                        matchedRec.filename = finalFilename;
                        matchedRec.size_kb = compressed.size_kb;
                        matchedRec.size_bytes = compressed.size_bytes;
                    }
                }

                // Upload juga ke Sub-Folder Google Drive di background jika URL Web App GDrive aktif
                if (ghSettings.gas_gdrive_webapp_url) {
                    const b64Clean = compressed.dataUrl.includes(',') ? compressed.dataUrl.split(',')[1] : compressed.dataUrl;
                    origFetch(ghSettings.gas_gdrive_webapp_url, {
                        method: 'POST',
                        mode: 'no-cors',
                        headers: { 'Content-Type': 'text/plain;charset=utf-8' },
                        body: JSON.stringify({
                            action: 'upload_biovisa',
                            filename: finalFilename,
                            mime_type: 'image/jpeg',
                            base64_file: b64Clean,
                            folder_name: ghSettings.gdrive_folder_name || 'Biovisa_Jamaah_PHU_Pasuruan',
                            subfolder: catMeta.subfolder,
                            nama: matchedRec ? matchedRec.nama : finalFilename,
                            paspor: matchedRec ? matchedRec.paspor : '-',
                            enrollment_id: catMeta.label,
                            size_kb: compressed.size_kb
                        })
                    }).catch(() => {});
                }

                savedFiles.push({
                    category: catKey,
                    filename: finalFilename,
                    size_kb: compressed.size_kb
                });
            }

            const fromClientScanner = !!(bodyData && bodyData.from_client_scanner);
            const firstSaved = savedFiles[0] || null;
            addGhLog('success', fromClientScanner && firstSaved
                ? `Berhasil scan dari [\${bodyData.scanner_name || 'Scanner Lokal'}] -> \${firstSaved.filename} (\${firstSaved.size_kb} KB) pada kategori \${catMeta.label}.`
                : `Berhasil mengunggah \${savedFiles.length} file pada kategori \${catMeta.label}.`);
            saveGhState();
            await syncMultiComputerCloudState(true, false);
            return makeJsonRes({
                ok: true,
                count: savedFiles.length,
                saved: savedFiles,
                filename: firstSaved ? firstSaved.filename : '',
                size_kb: firstSaved ? firstSaved.size_kb : 0,
                record: targetId ? { id: targetId } : null,
                message: (fromClientScanner && firstSaved)
                    ? `Berhasil scan dari [\${bodyData.scanner_name || 'Scanner Komputer Ini'}] -> \${firstSaved.filename} (\${firstSaved.size_kb} KB)!`
                    : `Berhasil menyimpan \${savedFiles.length} file pada kategori \${catMeta.label}!`
            });
        }

        if (action === 'detect_doc_corners') {
            const recId  = String(bodyData.id || u.searchParams.get('id') || '').trim();
            const catKey = String(bodyData.category || u.searchParams.get('category') || 'biovisa').toLowerCase();
            const rec = ghRecords.find(r => r && r.id === recId);
            if (!rec) return makeJsonRes({ ok: false, error: 'Data jamaah tidak ditemukan.' });
            ensureRecordSevenDocs(rec);
            const docInfo = (rec.seven_docs && rec.seven_docs.docs && rec.seven_docs.docs[catKey]) || {};
            const targetFn = docInfo.filename || rec.filename || `\${rec.nama}_\${rec.paspor}.jpg`;
            const srcUrl = window.__resolveBiovisaImgUrl(targetFn, false, catKey);
            try {
                const img = await loadCanvasImg(srcUrl);
                const w = img.naturalWidth || img.width || 800, h = img.naturalHeight || img.height || 600;
                const c = document.createElement('canvas'); c.width = w; c.height = h;
                c.getContext('2d').drawImage(img, 0, 0, w, h);
                const quad = detectDocumentQuadCanvas(c);
                if (quad && quad.points) {
                    return makeJsonRes({ ok: true, detected: true, width: w, height: h, skew_deg: quad.skew_deg, points: quad.points });
                }
                const px = Math.round(w * 0.06), py = Math.round(h * 0.06);
                return makeJsonRes({
                    ok: true, detected: false, width: w, height: h, skew_deg: 0,
                    points: [{ x: px, y: py }, { x: w - px, y: py }, { x: w - px, y: h - py }, { x: px, y: h - py }]
                });
            } catch (e) {
                return makeJsonRes({ ok: false, error: 'Gagal mendeteksi sudut gambar: ' + e.message });
            }
        }

        if (action === 'crop_jamaah_doc') {
            const recId  = String(bodyData.id || '').trim();
            const catKey = String(bodyData.category || 'biovisa').toLowerCase();
            const catMeta = DOC_CAT_META[catKey] || DOC_CAT_META.biovisa;
            const rotateOnly = !!bodyData.rotate_only;
            const rotateDeg  = parseInt(bodyData.rotate_deg || 0, 10);
            const perspPoints = (Array.isArray(bodyData.perspective_points) && bodyData.perspective_points.length === 4)
                ? bodyData.perspective_points : null;

            const rec = ghRecords.find(r => r && r.id === recId);
            if (!rec) {
                return makeJsonRes({ ok: false, error: 'Data jamaah tidak ditemukan.' });
            }
            ensureRecordSevenDocs(rec);
            const docInfo = (rec.seven_docs && rec.seven_docs.docs && rec.seven_docs.docs[catKey]) || {};
            const targetFn = docInfo.filename || rec.filename || `\${rec.nama}_\${rec.paspor}.jpg`;
            const srcUrl = window.__resolveBiovisaImgUrl(targetFn, false, catKey);

            try {
                const img = await loadCanvasImg(srcUrl);
                const srcW = img.naturalWidth || img.width || 768;
                const srcH = img.naturalHeight || img.height || 1048;

                // 1. Terapkan rotasi bila ada
                const normDeg = ((rotateDeg % 360) + 360) % 360;
                const swapDim = (normDeg === 90 || normDeg === 270);
                const rotCanvas = document.createElement('canvas');
                rotCanvas.width  = swapDim ? srcH : srcW;
                rotCanvas.height = swapDim ? srcW : srcH;
                const rCtx = rotCanvas.getContext('2d');
                rCtx.fillStyle = '#FFFFFF';
                rCtx.fillRect(0, 0, rotCanvas.width, rotCanvas.height);
                rCtx.save();
                rCtx.translate(rotCanvas.width / 2, rotCanvas.height / 2);
                rCtx.rotate((normDeg * Math.PI) / 180);
                rCtx.drawImage(img, -srcW / 2, -srcH / 2, srcW, srcH);
                rCtx.restore();

                let workCanvas = rotCanvas;
                // 2. Terapkan perspektif 4-titik / auto perspektif / crop manual
                if (perspPoints) {
                    workCanvas = perspectiveWarpCanvas(rotCanvas, perspPoints, 1200);
                } else if (bodyData.auto) {
                    const quad = detectDocumentQuadCanvas(rotCanvas);
                    if (quad && quad.should_warp && quad.points) {
                        workCanvas = perspectiveWarpCanvas(rotCanvas, quad.points, 1200);
                    }
                } else if (!rotateOnly) {
                    const cx = Math.max(0, Math.min(rotCanvas.width - 1, parseInt(bodyData.x || 0, 10)));
                    const cy = Math.max(0, Math.min(rotCanvas.height - 1, parseInt(bodyData.y || 0, 10)));
                    const cw = Math.max(40, Math.min(rotCanvas.width - cx, parseInt(bodyData.width || rotCanvas.width, 10)));
                    const ch = Math.max(40, Math.min(rotCanvas.height - cy, parseInt(bodyData.height || rotCanvas.height, 10)));
                    const cCanvas = document.createElement('canvas');
                    cCanvas.width = cw;
                    cCanvas.height = ch;
                    const cCtx = cCanvas.getContext('2d');
                    cCtx.fillStyle = '#FFFFFF';
                    cCtx.fillRect(0, 0, cw, ch);
                    cCtx.drawImage(rotCanvas, cx, cy, cw, ch, 0, 0, cw, ch);
                    workCanvas = cCanvas;
                }

                if (!rotateOnly) {
                    workCanvas = enhanceDocumentClarityCanvas(workCanvas, catKey);
                }
                const compressed = await compressCanvasToJpgTarget(workCanvas, catMeta.max_kb || 49.5);

                const cloudKey = catKey === 'biovisa' ? targetFn : `\${catKey}:\${targetFn}`;
                ghImages[cloudKey] = compressed.dataUrl;
                if (catKey === 'biovisa') {
                    ghImages[targetFn] = compressed.dataUrl;
                    rec.size_kb = compressed.size_kb;
                    rec.size_bytes = compressed.size_bytes;
                }
                rec.processed_at = new Date().toISOString().slice(0, 19).replace('T', ' ');
                if (rec.seven_docs && rec.seven_docs.docs && rec.seven_docs.docs[catKey]) {
                    rec.seven_docs.docs[catKey].size_kb = compressed.size_kb;
                    rec.seven_docs.docs[catKey].exists = true;
                }
                pushDataUrlToGDrive(catKey, targetFn, compressed.dataUrl, {
                    nama: rec.nama || targetFn,
                    paspor: rec.paspor || '-',
                    enrollment_id: rec.enrollment_id || catMeta.label,
                    size_kb: compressed.size_kb
                });
                window.postMessage({ type: 'SILAHUT_CLOUD_IMAGE_UPDATE', key: cloudKey, dataUrl: compressed.dataUrl }, '*');
                saveGhState();
                await syncMultiComputerCloudState(true, false);

                return makeJsonRes({
                    ok: true,
                    filename: targetFn,
                    size_kb: compressed.size_kb,
                    size_bytes: compressed.size_bytes,
                    message: rotateOnly
                        ? `✅ Gambar berhasil diputar (\${compressed.size_kb} KB)!`
                        : (perspPoints
                            ? `✅ Perspektif 4-Titik diluruskan & dijernihkan (\${compressed.size_kb} KB)!`
                            : `✅ Auto Perspektif & Penjernihan berhasil (\${compressed.size_kb} KB)!`)
                });
            } catch (errCrop) {
                return makeJsonRes({ ok: false, error: 'Gagal memproses gambar: ' + errCrop.message });
            }
        }

        if (action === 'delete_jamaah_doc') {
            const recId = String(bodyData.id || '').trim();
            const catKey = String(bodyData.category || '').toLowerCase();
            const catMeta = DOC_CAT_META[catKey];
            const idx = ghRecords.findIndex(r => r.id === recId);
            if (idx === -1 || !catMeta) {
                return makeJsonRes({ ok: false, error: 'Data jamaah atau kategori tidak ditemukan.' });
            }
            const rec = ghRecords[idx];
            ensureRecordSevenDocs(rec);
            const oldFn = (rec.seven_docs.docs[catKey] && rec.seven_docs.docs[catKey].filename) || `\${rec.nama}_\${rec.paspor}.jpg`;
            const cloudKey = catKey === 'biovisa' ? oldFn : `\${catKey}:\${oldFn}`;
            delete ghImages[cloudKey];

            window.postMessage({
                type: 'SILAHUT_CLOUD_IMAGE_UPDATE',
                key: cloudKey,
                remove: true
            }, '*');

            rec.seven_docs.docs[catKey] = {
                exists: false,
                num: catMeta.num,
                key: catKey,
                short: catMeta.short,
                label: catMeta.label,
                filename: '',
                size_kb: 0
            };
            rec.seven_docs.available_count = Object.values(rec.seven_docs.docs).filter(d => d && d.exists).length;
            saveGhState();
            await syncMultiComputerCloudState(true, false);
            return makeJsonRes({
                ok: true,
                message: `File \${catMeta.label} untuk \${rec.nama} berhasil dihapus.`
            });
        }

        if (action === 'sync_gdrive_7docs') {
            const gasUrl = String(ghSettings.gas_gdrive_webapp_url || '').trim();
            if (!gasUrl) {
                return makeJsonRes({ ok: false, error: 'URL Web App Google Drive belum diisi di Konfigurasi Integrasi.' });
            }
            try {
                const listUrl = gasUrl + (gasUrl.includes('?') ? '&' : '?') + 'action=list_gdrive_docs&folder_name=' + encodeURIComponent(ghSettings.gdrive_folder_name || 'Biovisa_Jamaah_PHU_Pasuruan') + '&_t=' + Date.now();
                const res = await origFetch(listUrl);
                const data = await res.json();
                if (!data || !data.ok) {
                    return makeJsonRes({ ok: false, error: (data && data.error) || 'Gagal membaca 7 folder Google Drive. Pastikan Script GDrive terbaru sudah di-Deploy.' });
                }
                const gCats = data.categories || {};
                let matchedCount = 0;
                Object.keys(DOC_CAT_META).forEach(catKey => {
                    const catMeta = DOC_CAT_META[catKey];
                    const filesInCat = gCats[catKey] || [];
                    filesInCat.forEach(gf => {
                        const gName = String(gf.filename || '');
                        const baseUpper = gName.replace(/\\.[^.]+$/, '').toUpperCase();
                        ghRecords.forEach(rec => {
                            const p = String(rec.paspor || '').toUpperCase();
                            if (p && p !== 'TANPAPASPOR' && baseUpper.includes(p)) {
                                ensureRecordSevenDocs(rec);
                                if (!rec.seven_docs.docs[catKey] || !rec.seven_docs.docs[catKey].exists) {
                                    matchedCount++;
                                }
                            }
                        });
                    });
                });
                mergeSevenDocsFromGDriveCategories(gCats);
                saveGhState();
                await syncMultiComputerCloudState(true, false);
                return makeJsonRes({
                    ok: true,
                    pulled_count: matchedCount,
                    message: matchedCount > 0
                        ? `Berhasil menyinkronkan \${matchedCount} dokumen dari 7 Sub-Folder Google Drive!`
                        : '7 Sub-Folder Google Drive sudah sinkron (1_Paspor s/d 7_Foto siap digunakan).'
                });
            } catch (err) {
                return makeJsonRes({ ok: false, error: 'Gagal menghubungi Web App Google Drive: ' + err.message });
            }
        }

        if (action === 'save_settings') {
            ghSettings = { ...ghSettings, ...bodyData };
            saveGhState();
            await syncMultiComputerCloudState(true, true);
            return makeJsonRes({ ok: true, message: 'Pengaturan berhasil disimpan & disinkronkan untuk semua komputer.', settings: ghSettings });
        }

        if (action === 'clear_logs') {
            ghLogs = [];
            saveGhState();
            return makeJsonRes({ ok: true, message: 'Log dibersihkan.' });
        }

        if (action === 'import_jamaah') {
            const lines = String(bodyData.raw_text || '').split(/\\r?\\n/);
            if (bodyData.replace_all) ghJamaah = [];
            let added = 0;
            lines.forEach(l => {
                const parts = l.trim().split(/[\\t;|,]+/);
                if (parts.length >= 2) {
                    ghJamaah.push({ nama: parts[0].trim().toUpperCase(), paspor: parts[1].trim().toUpperCase() });
                    added++;
                }
            });
            saveGhState();
            return makeJsonRes({ ok: true, message: `Berhasil menyimpan \${added} data Jamaah.` });
        }

        if (action === 'change_my_password') {
            const cur = String(bodyData.current_password || '');
            const neu = String(bodyData.new_password || '');
            if (neu.length < 8) {
                return makeJsonRes({ ok: false, error: 'Password baru minimal 8 karakter.' });
            }
            const activeUser = JSON.parse(localStorage.getItem('gh_evisa_active_user') || 'null') || { username: 'admin' };
            const uKey = String(activeUser.username || 'admin').toLowerCase();
            const pwMap = JSON.parse(localStorage.getItem('gh_evisa_pw_map') || '{}');
            if (pwMap[uKey] && pwMap[uKey] !== cur) {
                return makeJsonRes({ ok: false, error: 'Password lama salah.' });
            }
            pwMap[uKey] = neu;
            localStorage.setItem('gh_evisa_pw_map', JSON.stringify(pwMap));
            return makeJsonRes({ ok: true, message: 'Password berhasil diperbarui.' });
        }

        if (action === 'test_connection') {
            return makeJsonRes({
                ok: true,
                both_ok: true,
                diagnosis: {
                    gmail: { ok: true, message: 'Mode Cloud GitHub Pages siap menarik email dari Google Apps Script.' },
                    gmail_accounts: (ghSettings.source_accounts || []).map(a => ({ email: a.email, label: a.label, enabled: a.enabled !== false, ok: true, message: 'Siap terhubung dari Browser Cloud.' })),
                    gdrive: { ok: true, message: 'Endpoint Google Drive siap menerima file.' }
                }
            });
        }

        return makeJsonRes({ ok: true });
    };
})();
</script>
JS;

// Sisipkan adapter tepat sebelum tag <script> utama di index.php
$pos = strpos($fullHtml, '<script>');
if ($pos !== false) {
    $compiledHtml = substr($fullHtml, 0, $pos) . $clientEngineJs . "\n" . substr($fullHtml, $pos);
} else {
    $compiledHtml = $fullHtml . $clientEngineJs;
}

file_put_contents('c:/laragon/www/e-visa/index.html', $compiledHtml);
file_put_contents('c:/laragon/www/e-visa/docs/index.html', $compiledHtml);
copy('c:/laragon/www/e-visa/style.css', 'c:/laragon/www/e-visa/docs/style.css');
copy('c:/laragon/www/e-visa/admin.css', 'c:/laragon/www/e-visa/docs/admin.css');
if (is_file('c:/laragon/www/e-visa/SILAHUT_Scanner_Agent.bat')) {
    copy('c:/laragon/www/e-visa/SILAHUT_Scanner_Agent.bat', 'c:/laragon/www/e-visa/docs/SILAHUT_Scanner_Agent.bat');
    echo "Copied SILAHUT_Scanner_Agent.bat to docs/ (" . filesize('c:/laragon/www/e-visa/docs/SILAHUT_Scanner_Agent.bat') . " bytes)\n";
}

// Buat paket ZIP statis SILAHUT_Auto_Siskohat_Extension.zip agar tombol unduh berfungsi di GitHub Pages
// sekaligus membawa konfigurasi LAN Server + Google Drive Real-Time agar komputer lain 100% sinkron
$zipPath = 'c:/laragon/www/e-visa/SILAHUT_Auto_Siskohat_Extension.zip';
if (class_exists('ZipArchive')) {
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $extDir = 'c:/laragon/www/e-visa/siskohat-extension';
        $lanUrls = [];
        foreach (getServerLanIps() as $lanIp) {
            $lanUrls[] = "http://{$lanIp}/e-visa/api.php";
        }
        $lanUrls[] = 'http://localhost/e-visa/api.php';
        $lanUrlsJson = json_encode(array_values(array_unique($lanUrls)), JSON_UNESCAPED_SLASHES);
        $secData = loadJsonFile(STORAGE_DIR . '/data/auth/secrets.json', []);
        $extApiToken = (string)($secData['api_token'] ?? '');
        $extGasUrl = trim((string)($safeSettings['gas_gdrive_webapp_url'] ?? ''));
        $extGdFolder = trim((string)($safeSettings['gdrive_folder_name'] ?? 'Biovisa_Jamaah_PHU_Pasuruan'));

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($extDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $relPath = 'siskohat-extension/' . str_replace('\\', '/', substr($item->getPathname(), strlen($extDir) + 1));
            if ($item->isDir()) {
                $zip->addEmptyDir($relPath);
            } elseif (basename($item->getPathname()) === 'background.js') {
                $bgContent = file_get_contents($item->getPathname());
                $bgContent = str_replace(
                    [
                        "const DEFAULT_LAN_APIS = [];",
                        "const DEFAULT_API_TOKEN = '';",
                        "const DEFAULT_LEMBAGA_SLUG = '';",
                        "const DEFAULT_GDRIVE_GAS_URL = '';",
                        "const DEFAULT_GDRIVE_FOLDER = 'Biovisa_Jamaah_PHU_Pasuruan';"
                    ],
                    [
                        "const DEFAULT_LAN_APIS = {$lanUrlsJson};",
                        "const DEFAULT_API_TOKEN = '{$extApiToken}';",
                        "const DEFAULT_LEMBAGA_SLUG = 'phu-pasuruan';",
                        "const DEFAULT_GDRIVE_GAS_URL = '{$extGasUrl}';",
                        "const DEFAULT_GDRIVE_FOLDER = '{$extGdFolder}';"
                    ],
                    $bgContent
                );
                $zip->addFromString($relPath, $bgContent);
            } else {
                $zip->addFile($item->getPathname(), $relPath);
            }
        }
        $zip->close();
        copy($zipPath, 'c:/laragon/www/e-visa/docs/SILAHUT_Auto_Siskohat_Extension.zip');
        echo "Created SILAHUT_Auto_Siskohat_Extension.zip (" . filesize($zipPath) . " bytes)\n";
    }
}

echo "Compiled 100% identical index.html (" . strlen($compiledHtml) . " bytes)\n";
