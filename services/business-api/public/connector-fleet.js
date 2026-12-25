/* Explicit stored-source snapshots; no polling or operational commands. */
window.renderConnectorFleetAction = (root, { api, actor, openDiagnostics, filterState }) => {
    const viewer = actor();
    if (!viewer || !['vendor', 'admin'].includes(viewer.role)) return;
    const panel = document.createElement('section');
    root.append(panel);
    // A locale/command-history refresh re-creates this widget. Preserve only
    // the current authenticated actor's in-memory form draft; never issue a
    // station read automatically or persist the scoped ID across accounts.
    const validStation = value => value === '' ||
        (typeof value === 'string' && /^[1-9][0-9]*$/.test(value) &&
         Number.isSafeInteger(Number(value)));
    let selectedStation = validStation(filterState?.selectedStation)
        ? filterState.selectedStation : '';
    let draftStation = validStation(filterState?.draftStation)
        ? filterState.draftStation : selectedStation;
    const paging = new Set();
    let generation = 0, request, disposed = false;
    let form;
    function removeResults(keepPaging = false) {
        let item = form?.nextSibling;
        while (item) {
            const next = item.nextSibling;
            if (!keepPaging || !paging.has(item)) item.remove();
            item = next;
        }
    }
    let selectedRegistration = '', draftRegistration = '';
    const registrationLabels = () => ({
        not_prepared: t('Not prepared', 'غير مجهز'),
        prepared: t('Prepared', 'مجهز'),
        registering: t('Registration in progress', 'التسجيل قيد التنفيذ'),
        requires_inspection: t('Requires registration inspection', 'يتطلب فحص التسجيل'),
        registered: t('Registration recorded locally', 'التسجيل محفوظ محلياً'),
    });
    const t = (en, ar) => document.documentElement.lang === 'ar' ? ar : en;
    const node = (tag, text) => { const n = document.createElement(tag); n.textContent = text; return n; };
    const current = n => !disposed && panel.isConnected && !document.hidden && actor() === viewer && n === generation;
    const button = (label, fn) => {
        const b = node('button', label);
        b.type = 'button';
        b.onclick = () => {
            if (b.isConnected && !b.disabled && current(generation)) return fn();
        };
        panel.append(b);
        return b;
    };
    function clear() { paging.clear(); generation++; request?.abort(); panel.replaceChildren(); form = undefined; }
    function reset() {
        clear();
        panel.append(node('h3', t('Recorded connector fleet', 'سجل موصلات الأسطول')),
            node('p', t('Snapshot of simulator reports only. No physical availability, connectivity or command authority is verified.', 'لقطة لتقارير المحاكي فقط. لم يُتحقق من التوفر أو الاتصال الفعلي ولا تمنح صلاحية الأوامر.')));
        if (actor() !== viewer || document.hidden) return;
        form = document.createElement('form');
        const currentForm = form;
        const field = node('label', t('Station ID (optional)', 'معرف المحطة (اختياري)'));
        const station = document.createElement('input'); station.name = 'fleet-station'; station.type = 'number'; station.min = '1'; station.step = '1'; station.value = draftStation; field.append(station);
        // Input is draft-only, not permission to send a request. Rebuilding
        // this same-actor panel must not silently erase an explicitly typed
        // station before the user clicks Read.
        // Keep focus and drafts while retiring results and in-flight reads
        // for the previous scope. Only completed snapshot paging survives a draft edit.
        const invalidateScope = () => {
            generation++;
            request?.abort();
            removeResults(true);
        };
        station.oninput = () => {
            if (!currentForm.isConnected || actor() !== viewer || document.hidden) return;
            invalidateScope();
            draftStation = station.value.trim();
            if (filterState) filterState.draftStation = draftStation;
        };
        const submit = node('button', t('Read connector snapshot', 'قراءة لقطة الموصلات')); submit.type = 'submit';
        const direct = node('button', t('Read direct charger inventory', 'قراءة مخزون الشواحن المباشرة')); direct.type = 'button';
        direct.onclick = () => {
            if (!currentForm.isConnected || actor() !== viewer || document.hidden) return;
            const id = station.value.trim();
            if (!station.reportValidity() || !validStation(id)) return;
            selectedStation = draftStation = id;
            selectedRegistration = draftRegistration = registration.value;
            if (filterState) { filterState.selectedStation = id; filterState.draftStation = id; }
            void loadDirect(1);
        };
        const registrationField = node('label', t('Direct registration workflow', 'مسار التسجيل المباشر'));
        const registration = document.createElement('select');
        registration.name = 'fleet-registration-state';
        const all = node('option', t('All registration states', 'كل حالات التسجيل')); all.value = ''; registration.append(all);
        for (const [key, label] of Object.entries(registrationLabels())) {
            const option = node('option', label); option.value = key; registration.append(option);
        }
        registration.value = draftRegistration;
        registration.onchange = () => {
            if (!currentForm.isConnected || actor() !== viewer || document.hidden) return;
            invalidateScope();
            draftRegistration = registration.value;
        };
        registrationField.append(registration);
        form.append(field, submit, registrationField, direct); panel.append(form);
        form.onsubmit = e => {
            e.preventDefault();
            if (!currentForm.isConnected || actor() !== viewer || document.hidden) return;
            const id = station.value.trim();
            if (!station.reportValidity() || !validStation(id)) return;
            selectedStation = id;
            draftStation = id;
            if (filterState) {
                filterState.selectedStation = id;
                filterState.draftStation = id;
            }
            void load(1);
        };
    }
    async function loadDirect(page) {
        const n = ++generation;
        paging.clear();
        request?.abort(); request = new AbortController();
        if (!current(n)) return;
        const query = new URLSearchParams({page: String(page), ...(selectedStation ? {station_id: selectedStation} : {}), ...(selectedRegistration ? {registration_state: selectedRegistration} : {})});
        removeResults();
        panel.append(node('p', t('Reading direct inventory…', 'جارٍ قراءة المخزون المباشر…')));
        const unknown = t('Registered source unavailable or unverified; status unknown.', 'المصدر المسجل غير متاح أو غير متحقق؛ الحالة مجهولة.');
        const timestamp = value => typeof value === 'string' && value.length <= 50 &&
            /^\d{4}-\d\d-\d\dT/.test(value) && Number.isFinite(Date.parse(value));
        try {
            const data = await api('charging-operations/registered-chargers?' + query, 'GET', undefined, request.signal);
            if (!current(n)) return;
            const p = data?.chargers, ids = new Set();
            if (data?.scope !== 'direct_charger_fleet' || data.evidence !== 'INVENTORY_ONLY' ||
                ['physical_availability_verified','remote_control_authorized','billing_authority'].some(k => data[k] !== false) ||
                !timestamp(data.as_of) || !Array.isArray(p?.data) || p.data.length > 25 ||
                p.current_page !== page || !Number.isSafeInteger(p.last_page) || p.last_page < 1) throw Error('Invalid direct inventory');
            for (const row of p.data) {
                if (!row || !['company_id','charger_id','station_id'].every(k => Number.isSafeInteger(row[k]) && row[k] > 0) ||
                    ids.has(row.charger_id) || !['1.6','2.0.1'].includes(row.protocol) ||
                    typeof row.station_name !== 'string' || typeof row.asset_reference !== 'string' ||
                    row.state !== 'not_inspected' ||
                    (row.local_registration_state !== undefined && !Object.hasOwn(registrationLabels(), row.local_registration_state)) ||
                    (selectedRegistration && row.local_registration_state !== selectedRegistration) || (selectedStation && String(row.station_id) !== selectedStation)) throw Error('Invalid direct target');
                ids.add(row.charger_id);
            }
            removeResults();
            panel.append(node('h4', t('Direct charger fleet inventory', 'مخزون أسطول الشواحن المباشرة')),
                node('p', t('Inventory only; registration, physical availability and command authority are not verified.', 'المخزون فقط؛ لم يتم التحقق من التسجيل أو التوفر الفعلي أو صلاحية الأوامر.')));
            const cells = new Map();
            for (const row of p.data) {
                const card = document.createElement('article'), cell = document.createElement('section');
                card.append(node('h4', row.station_name + ' · ' + row.asset_reference),
                    node('p', 'OCPP ' + row.protocol), cell);
                if (row.local_registration_state !== undefined)
                    card.insertBefore(node('p', registrationLabels()[row.local_registration_state]), cell);
                cell.append(node('p', t('Source not inspected', 'لم يُفحص المصدر')));
                cells.set(row.charger_id, cell);
                panel.append(card);
            }
            if (p.data.length) {
                const read = button(t('Read registered sources for this page', 'قراءة المصادر المسجلة لهذه الصفحة'), async () => {
                    if (read.disabled || !read.isConnected || actor() !== viewer || document.hidden) return;
                    const epoch = ++generation;
                    paging.clear();
                    request?.abort(); request = new AbortController();
                    const signal = request.signal;
                    read.disabled = true;
                    for (const cell of cells.values()) cell.replaceChildren(node('p', t('Reading live source…', 'جارٍ قراءة المصدر المباشر…')));
                    const results = new Map();
                    try {
                        for (let i = 0; i < p.data.length; i += 4) {
                            if (!current(epoch)) return;
                            await Promise.all(p.data.slice(i, i + 4).map(async target => {
                                try {
                                    const reply = await api('vendor-ops/companies/' + target.company_id + '/chargers/' + target.charger_id + '/live-connectors', 'GET', undefined, signal);
                                    if (!current(epoch)) return;
                                    const statuses = target.protocol === '1.6'
                                        ? ['Available','Preparing','Charging','SuspendedEV','SuspendedEVSE','Finishing','Reserved','Unavailable','Faulted']
                                        : ['Available','Occupied','Reserved','Unavailable','Faulted'];
                                    if (!reply || reply.company_id !== target.company_id || reply.charger_id !== target.charger_id ||
                                        reply.protocol !== target.protocol || reply.evidence !== 'REGISTERED_DIRECT_SOURCE' ||
                                        reply.source_identity_rechecked !== true || reply.local_mapping_verified !== false ||
                                        reply.source_topology_matches_local !== false || typeof reply.source_topology_complete !== 'boolean' ||
                                        typeof reply.source_online !== 'boolean' ||
                                        ['physical_availability_verified','remote_control_authorized','commands_sent'].some(k => reply[k] !== false) ||
                                        !timestamp(reply.observed_at) ||
                                        (reply.source_last_message_at !== undefined && !timestamp(reply.source_last_message_at)) ||
                                        (reply.source_firmware_version !== undefined && reply.source_firmware_version !== null &&
                                            (typeof reply.source_firmware_version !== 'string' || reply.source_firmware_version.length > 100)) ||
                                        !Array.isArray(reply.connectors) || reply.connectors.length > 100 ||
                                        (reply.source_topology_complete && !reply.connectors.length)) throw Error('Invalid direct source');
                                    const seen = new Set();
                                    for (const row of reply.connectors) {
                                        if (!row || row.mapping_id !== null || row.operator_maintenance_blocked !== null ||
                                            !Number.isSafeInteger(row.source_evse_number) ||
                                            (target.protocol === '1.6' ? row.source_evse_number !== 0 : row.source_evse_number < 1 || row.source_evse_number > 1000) ||
                                            !Number.isSafeInteger(row.source_connector_number) || row.source_connector_number < 1 || row.source_connector_number > 100 ||
                                            !['recent','stale','unknown'].includes(row.state) ||
                                            row.physical_available !== false || row.remote_control_authorized !== false ||
                                            (row.error_code !== null && (typeof row.error_code !== 'string' || row.error_code.length > 80 ||
                                                (!['','NoError'].includes(row.error_code) && row.reported_status !== 'Faulted'))) ||
                                            (row.state !== 'recent' && row.error_code !== null) ||
                                            (row.state === 'recent' ? (!reply.source_online || !reply.source_topology_complete ||
                                                !statuses.includes(row.reported_status) || !timestamp(row.source_event_at)) : row.reported_status !== null)) throw Error('Invalid direct connector');
                                        const key = row.source_evse_number + ':' + row.source_connector_number;
                                        if (seen.has(key)) throw Error('Duplicate target');
                                        seen.add(key);
                                    }
                                    const coverage = reply.review_coverage;
                                    if (coverage !== undefined && (!coverage ||
                                        coverage.evidence !== 'DIRECT_CONNECTOR_REVIEW_COVERAGE_ONLY' ||
                                        !['requires_review','all_identities_reviewed'].includes(coverage.state) ||
                                        ['charging_mapping_created','physical_availability_verified','remote_control_authorized'].some(k => coverage[k] !== false) ||
                                        !['inventory_count','source_target_count','current_review_count'].every(k => Number.isSafeInteger(coverage[k]) && coverage[k] >= 0 && coverage[k] <= 101) ||
                                        coverage.source_target_count !== reply.connectors.length ||
                                        coverage.current_review_count > Math.min(coverage.inventory_count, coverage.source_target_count) ||
                                        (coverage.state === 'all_identities_reviewed' && (!reply.source_online || !reply.source_topology_complete ||
                                            coverage.inventory_count < 1 || coverage.inventory_count > 100 ||
                                            coverage.inventory_count !== coverage.source_target_count ||
                                            coverage.inventory_count !== coverage.current_review_count ||
                                            reply.connectors.some(row => row.state !== 'recent'))))) throw Error('Invalid review coverage');
                                    results.set(target.charger_id, reply);
                                } catch (e) {
                                    if ([401,403,419].includes(e.status)) throw e;
                                }
                            }));
                        }
                        if (!current(epoch)) return;
                        for (const [id, cell] of cells) {
                            const reply = results.get(id);
                            cell.replaceChildren();
                            if (!reply) { cell.append(node('p', unknown)); continue; }
                            cell.append(node('p', (reply.source_topology_complete
                                ? t('Source topology reported; local mappings not verified', 'أبلغ المصدر عن البنية؛ الربط المحلي غير متحقق')
                                : t('Source topology incomplete; live status unknown', 'بنية المصدر غير مكتملة؛ الحالة مجهولة')) + ' · ' + reply.observed_at));
                            cell.append(node('p', reply.source_online
                                ? t('Recent source connection report', 'تقرير اتصال حديث من المصدر')
                                : t('No recent source connection confirmed', 'لم يتم تأكيد اتصال حديث من المصدر')));
                            cell.append(node('p', t('Last source message', 'آخر رسالة من المصدر') + ': ' +
                                (reply.source_last_message_at ?? t('Unknown', 'غير معروف'))));
                            cell.append(node('p', t('Reported firmware', 'البرنامج الثابت المبلغ عنه') + ': ' +
                                (reply.source_firmware_version || t('Unknown', 'غير معروف'))));
                            const coverage = reply.review_coverage;
                            cell.append(node('p', !coverage
                                ? t('Connector review coverage unknown', 'تغطية مراجعة الموصلات غير معروفة')
                                : (coverage.state === 'all_identities_reviewed'
                                    ? t('All connector identities reviewed; charging not authorized', 'تمت مراجعة جميع هويات الموصلات؛ الشحن غير مصرح به')
                                    : t('Connector identity review incomplete', 'مراجعة هويات الموصلات غير مكتملة')) +
                                    ' · ' + coverage.current_review_count + '/' + coverage.inventory_count));
                            for (const row of reply.connectors) {
                                cell.append(node('p', row.source_evse_number + '/' + row.source_connector_number + ' · ' +
                                    (row.state === 'recent' ? (window.EvConnectorFreshness?.label(row.reported_status, document.documentElement.lang === 'ar') ?? row.reported_status)
                                        : t('Unknown or stale', 'مجهول أو قديم'))));
                                if (row.state === 'recent' && row.error_code && row.error_code !== 'NoError')
                                    cell.append(node('p', t('Reported connector error', 'خطأ الموصل المبلغ عنه') + ': ' + row.error_code));
                            }
                        }
                    } catch {
                        if (current(epoch)) { reset(); panel.append(node('p', unknown)); }
                    } finally { if (current(epoch)) read.disabled = false; }
                });
            } else panel.append(node('p', t('No direct chargers in this scope.', 'لا توجد شواحن مباشرة في هذا النطاق.')));
            const snapshot = selectedStation, registrationSnapshot = selectedRegistration;
            for (const [label,next,enabled] of [[t('Previous','السابق'),page-1,page>1],[t('Next','التالي'),page+1,page<p.last_page]]) {
                const control = button(label, () => { selectedStation = snapshot; selectedRegistration = registrationSnapshot; void loadDirect(next); });
                control.disabled = !enabled;
                paging.add(control);
            }
        } catch {
            if (current(n)) { removeResults(); panel.append(node('p', unknown)); }
        }
    }
    async function load(page) {
        const requestedStation = selectedStation;
        const n = ++generation;
        paging.clear();
        request?.abort(); request = new AbortController();
        if (!current(n)) return;
        const query = new URLSearchParams({page: String(page), ...(requestedStation ? {station_id: requestedStation} : {})});
        removeResults();
        panel.append(node('p', t('Reading recorded connectors…', 'جارٍ قراءة الموصلات المسجلة…')));
        try {
            const data = await api('charging-operations/connectors?' + query, 'GET', undefined, request.signal);
            if (!current(n)) return;
            if (data?.scope !== 'recorded_connector_fleet' || data.evidence !== 'SIMULATED_SOURCE' ||
                ['physical_availability_verified','remote_control','billing_authority'].some(k=>data[k] !== false) ||
                !Array.isArray(data.connectors?.data) || data.connectors.data.length > 25 ||
                !Number.isSafeInteger(data.connectors.current_page) || !Number.isSafeInteger(data.connectors.last_page) ||
                data.connectors.current_page !== page || data.connectors.last_page < 1 || typeof data.as_of !== 'string') throw Error('Invalid snapshot');
            const mappingIds = new Set();
            for (const row of data.connectors.data) {
                if (!row || mappingIds.has(row.mapping_id) || row.mapping_id <= 0) throw Error('Duplicate mapping');
                mappingIds.add(row.mapping_id);
                const f = row.status_freshness;
                if (row.operations_target != null && !['company_id','charger_id'].every(k => Number.isSafeInteger(row.operations_target[k]) && row.operations_target[k] > 0)) throw Error('Invalid navigation target');
                if (!Number.isSafeInteger(row.mapping_id) || !Number.isSafeInteger(row.station_id) ||
                    row.station_id < 1 || (requestedStation && String(row.station_id) !== requestedStation) ||
                    typeof row.station_name !== 'string' ||
                    ![null,'1.6','2.0.1'].includes(row.protocol) || typeof row.inventory_eligible_at_read !== 'boolean' ||
                    !f || !['recent','stale','unknown'].includes(f.state) || f.evidence !== 'SIMULATED_SOURCE' || f.physical_availability_verified !== false ||
                    (f.state === 'recent' && !['Available','Occupied','Preparing','Charging','SuspendedEV','SuspendedEVSE','Finishing','Reserved','Unavailable','Faulted'].includes(f.reported_status))) throw Error('Invalid source');
            }
            removeResults();
            panel.append(node('p', t('Snapshot time: ', 'وقت اللقطة: ') + data.as_of));
            const groups = new Map(), liveCells = new Map();
            for (const row of data.connectors.data) {
                const f = row.status_freshness, card = document.createElement('article');
                card.append(node('h4', `${row.station_name} · #${row.mapping_id}`), node('p', `${t('Protocol', 'البروتوكول')}: ${row.protocol ?? t('No qualified source', 'لا يوجد مصدر مؤهل')}`));
                card.append(node('p', !row.inventory_eligible_at_read ? t('Inventory unavailable or maintenance blocked', 'المخزون غير متاح أو محظور للصيانة') :
                    f.state === 'recent' ? t('Recent report at snapshot: ', 'تقرير حديث وقت اللقطة: ') + (window.EvConnectorFreshness?.label(f.reported_status, document.documentElement.lang === 'ar') ?? f.reported_status) :
                    f.state === 'stale' ? t('Stale report; current state unknown', 'تقرير قديم؛ الحالة الحالية غير معروفة') : t('Source state unknown', 'حالة المصدر غير معروفة')));
                if (f.observed_at) card.append(node('p', `${t('Source timestamp', 'وقت المصدر')}: ${f.observed_at}`));
                if (row.operations_target && typeof openDiagnostics === 'function') {
                    const b = node('button', t('Open source diagnostics', 'فتح تشخيص المصدر')); b.type = 'button';
                    b.onclick = async () => {
                        if (!b.isConnected || b.disabled || !current(generation)) return;
                        b.disabled = true;
                        try { await openDiagnostics(row.operations_target.company_id, row.operations_target.charger_id); }
                        catch { if (b.isConnected && current(generation)) card.append(node('p', t('Diagnostics unavailable. Recheck current access.', 'التشخيص غير متاح. تحقق من الوصول الحالي.'))); }
                        finally { if (b.isConnected && current(generation)) b.disabled = false; }
                    };
                    card.append(b);
                }
                const liveCell = node('p', '');
                liveCell.dataset.fleetLive = String(row.mapping_id);
                card.append(liveCell);
                liveCells.set(row.mapping_id, liveCell);
                if (row.operations_target) {
                    const {company_id, charger_id} = row.operations_target;
                    const key = company_id + ':' + charger_id;
                    if (!groups.has(key)) groups.set(key, {company_id, charger_id, rows: []});
                    groups.get(key).rows.push(row);
                }
                panel.append(card);
            }
            if (groups.size) {
                const unavailable = t('Live source unavailable or unqualified; state unknown.', 'المصدر المباشر غير متاح أو غير مؤهل؛ الحالة غير معروفة.');
                const liveRead = button(t('Read live sources for this page', 'قراءة المصادر المباشرة لهذه الصفحة'), async () => {

                    const liveEpoch = ++generation;
                    paging.clear();
                    request?.abort(); request = new AbortController();
                    const signal = request.signal;
                    liveRead.disabled = true;
                    for (const cell of liveCells.values()) cell.textContent = t('Reading live source…', 'جارٍ قراءة المصدر المباشر…');
                    const results = new Map();
                    const all = [...groups.values()];
                    try {
                        // At most four owned charger requests at a time; deduplicate by exact target.
                        // The existing per-charger API independently checks ownership and source identity.
                        for (let i = 0; i < all.length; i += 4) {
                            if (!current(liveEpoch)) return;
                            await Promise.all(all.slice(i, i + 4).map(async group => {
                                try {
                                    const reply = await api('vendor-ops/companies/' + group.company_id + '/chargers/' + group.charger_id + '/live-connectors', 'GET', undefined, signal);
                                    if (!current(liveEpoch)) return;
                                    const statuses = reply?.protocol === '1.6'
                                        ? ['Available','Preparing','Charging','SuspendedEV','SuspendedEVSE','Finishing','Reserved','Unavailable','Faulted']
                                        : ['Available','Occupied','Reserved','Unavailable','Faulted'];
                                    const timestamp = v => typeof v === 'string' && v.length <= 50 && /^\d{4}-\d\d-\d\dT/.test(v) && Number.isFinite(Date.parse(v));
                                    if (!reply || reply.company_id !== group.company_id || reply.charger_id !== group.charger_id ||
                                        !['1.6','2.0.1'].includes(reply.protocol) ||
                                        group.rows.some(row => row.protocol !== null && row.protocol !== reply.protocol) ||
                                        reply.evidence !== 'SIMULATED_CSMS_SOURCE' || reply.source_identity_rechecked !== true ||
                                        typeof reply.source_online !== 'boolean' || typeof reply.source_topology_matches_local !== 'boolean' ||
                                        ['physical_availability_verified','remote_control_authorized','commands_sent'].some(k => reply[k] !== false) ||
                                        !timestamp(reply.observed_at) || !Array.isArray(reply.connectors) ||
                                        reply.connectors.length < 1 || reply.connectors.length > 100) throw Error('Invalid live source');
                                    const byId = new Map();
                                    for (const row of reply.connectors) {
                                        if (!row || !Number.isSafeInteger(row.mapping_id) || row.mapping_id <= 0 || byId.has(row.mapping_id) ||
                                            !['recent','stale','unknown'].includes(row.state) ||
                                            row.physical_available !== false || row.remote_control_authorized !== false ||
                                            (row.state === 'recent'
                                                ? (!reply.source_online || !reply.source_topology_matches_local || !statuses.includes(row.reported_status) || !timestamp(row.source_event_at))
                                                : row.reported_status !== null)) throw Error('Invalid live connector');
                                        byId.set(row.mapping_id, row);
                                    }
                                    if (group.rows.some(row => !byId.has(row.mapping_id))) throw Error('Missing fleet mapping');
                                    for (const row of group.rows) results.set(row.mapping_id, {row: byId.get(row.mapping_id), at: reply.observed_at});
                                } catch (e) {
                                    if ([401, 403, 419].includes(e.status)) throw e;
                                    // Leave the entire affected charger unknown; never fall back to stored status.
                                }
                            }));
                        }
                        if (!current(liveEpoch)) return;
                        for (const [id, cell] of liveCells) {
                            const result = results.get(id);
                            if (!result) { cell.textContent = unavailable; continue; }
                            const row = result.row;
                            const label = row.state === 'recent'
                                ? t('Live source report at read: ', 'تقرير المصدر المباشر وقت القراءة: ') + (window.EvConnectorFreshness?.label(row.reported_status, document.documentElement.lang === 'ar') ?? row.reported_status)
                                : t('Live source state unknown or stale', 'حالة المصدر المباشر غير معروفة أو قديمة');
                            cell.textContent = label + ' · ' + result.at;
                        }
                    } catch {
                        if (current(liveEpoch)) {
                            reset();
                            panel.append(node('p', unavailable));
                        }
                    } finally {
                        if (current(liveEpoch)) liveRead.disabled = false;
                    }
                });
                panel.append(node('p', t('Live reads are separate simulator-source snapshots; no physical or command authority.', 'القراءات المباشرة لقطات مستقلة من المحاكي؛ لا تثبت التوفر الفعلي ولا تمنح صلاحية الأوامر.')));
            }
            if (!data.connectors.data.length) panel.append(node('p', t('No mapped connectors in this scope.', 'لا توجد موصلات مرتبطة ضمن هذا النطاق.')));
            const stationSnapshot = selectedStation;
            for (const [label, next, enabled] of [[t('Previous','السابق'), page - 1, page > 1], [t('Next','التالي'), page + 1, page < data.connectors.last_page]]) {
                const control = button(label, () => {selectedStation = stationSnapshot; void load(next);});
                control.disabled = !enabled;
                paging.add(control);
            }
        } catch (e) {
            if (!current(n)) return;
            removeResults(); panel.append(node('p', t('Connector snapshot unavailable. Refresh explicitly.', 'لقطة الموصلات غير متاحة. حدّث صراحةً.')));
        }
    }
    const visibility = () => reset();
    document.addEventListener('visibilitychange', visibility);
    window.addEventListener('pagehide', visibility);
    const observer = new MutationObserver(() => {
        if (!panel.isConnected) { disposed = true; clear(); observer.disconnect(); document.removeEventListener('visibilitychange', visibility); window.removeEventListener('pagehide', visibility); }
    });
    observer.observe(document.body, {childList: true, subtree: true});
    reset();
};
