/* Private Admin inventory. Self-hosted Leaflet; external tiles require explicit consent. */
window.EvAdminOperationsMap = (() => {
    const root = document.getElementById('admin-operations-map');
    if (!root) return {setActor() {}};
    let epoch = 0, sequence = 0, api = null, pending = null, map = null, markers = null;
    let fields, output, status, canvas, viewport, enable, disable, applied = {}, currentPage = 1;
    const text = (en, ar) => document.documentElement.lang === 'ar' ? ar : en;
    const node = (tag, en, ar = en) => {
        const element = document.createElement(tag);
        element.dataset.en = en; element.dataset.ar = ar; element.textContent = text(en, ar);
        return element;
    };
    const plain = (tag, value) => { const element = document.createElement(tag); element.textContent = String(value); return element; };
    const button = (en, ar, handler) => { const element = node('button', en, ar); element.type = 'button'; element.onclick = handler; return element; };
    const say = (en, ar) => { status.replaceChildren(node('span', en, ar)); };
    function erase() {
        sequence++; pending?.abort(); pending = null;
        output?.replaceChildren(); markers?.clearLayers();
    }
    function stopMap() {
        map?.remove(); map = markers = null;
        if (canvas) {
            // Leaflet removes its panes but retains container classes. Clear
            // the detached projection and focus state before another consent.
            canvas.replaceChildren(); canvas.className = ''; canvas.hidden = true;
            canvas.removeAttribute?.('tabindex');
        }
        if (viewport) { viewport.checked = false; viewport.disabled = true; }
        if (enable) enable.hidden = false;
        if (disable) disable.hidden = true;
    }
    function clear() { epoch++; erase(); stopMap(); api = null; root.replaceChildren(); }
    function collect() {
        const query = {};
        for (const [key, input] of Object.entries(fields)) if (!input.disabled && input.value.trim()) query[key] = input.value.trim();
        if (viewport.checked && map) {
            const b = map.getBounds(), width = b.getEast() - b.getWest();
            const normalize = value => ((value + 180) % 360 + 360) % 360 - 180;
            Object.assign(query, {south: String(Math.max(-90, b.getSouth())), north: String(Math.min(90, b.getNorth())),
                west: String(width >= 360 ? -180 : normalize(b.getWest())), east: String(width >= 360 ? 180 : normalize(b.getEast()))});
        }
        return query;
    }
    const safeInt = value => Number.isSafeInteger(value) && value >= 0;
    function safe(data, partner) {
        if (data?.scope !== (partner ? 'authorized_published_partner_reports' : 'platform_inventory_all_companies') || data.charging_authority_granted !== false || data.payment_authority_granted !== false ||
            !Array.isArray(data.data) || data.data.length > 25 || !safeInt(data.current_page) || !safeInt(data.last_page) || !safeInt(data.total) || typeof data.as_of !== 'string') return false;
        if (partner) return data.data.every(row => safeInt(row.id) && row.id > 0 && safeInt(row.provider_id) && row.provider_id > 0 &&
            typeof row.name === 'string' && typeof row.provider_label === 'string' &&
            Number.isFinite(row.latitude) && Math.abs(row.latitude) <= 90 && Number.isFinite(row.longitude) && Math.abs(row.longitude) <= 180 &&
            row.evidence === 'PARTNER_REPORTED_UNVERIFIED' && row.availability === 'unknown' && row.physical_availability_verified === false &&
            row.remote_control === false && row.reservable === false && row.billing_eligible === false);
        return data.data.every(row => safeInt(row.id) && row.id > 0 && typeof row.name === 'string' && typeof row.source === 'string' &&
            Number.isFinite(row.latitude) && Math.abs(row.latitude) <= 90 && Number.isFinite(row.longitude) && Math.abs(row.longitude) <= 180 &&
            safeInt(row.charger_count) && safeInt(row.mapped_connector_count) && row.availability === 'unknown' && row.physical_availability_verified === false && row.remote_control === false &&
            (row.company === null || (safeInt(row.company?.id) && typeof row.company.name === 'string' && typeof row.company.review_status === 'string')));
    }
    async function load(page = 1, fresh = false) {
        if (!api || document.hidden) return;
        const filters = fresh ? collect() : applied;
        erase();
        const ownEpoch = epoch, ownSequence = sequence, controller = new AbortController(); pending = controller;
        say('Loading private operations inventory…', 'جارٍ تحميل مخزون العمليات الخاص…');
        try {
            const data = await api('admin/operations/map?' + new URLSearchParams({...filters, page: String(page)}), 'GET', undefined, controller.signal);
            if (ownEpoch !== epoch || ownSequence !== sequence || controller.signal.aborted || document.hidden) return;
            const partner = filters.source_scope === 'partner';
            if (!safe(data, partner)) throw Error('Unexpected map contract');
            applied = filters; currentPage = data.current_page;
            say(`Loaded ${data.data.length} of ${data.total} locations · page ${currentPage}/${data.last_page} · as of ${data.as_of}`,
                `تم تحميل ${data.data.length} من ${data.total} موقع · الصفحة ${currentPage}/${data.last_page} · وقت القراءة ${data.as_of}`);
            for (const row of data.data) {
                const card = document.createElement('article'); card.dataset.stationId = String(row.id);
                if (partner) {
                    delete card.dataset.stationId; card.dataset.partnerRecordId = String(row.id);
                    card.append(plain('h4', row.name + ' · #' + row.id),
                        plain('p', row.provider_label), plain('p', row.country ?? '—'),
                        node('p', 'Partner-reported, unverified location. Physical availability unknown; no charging, booking or billing authority.',
                            'موقع أبلغ عنه الشريك وغير متحقق منه. التوفر الفعلي غير معروف؛ لا صلاحية للشحن أو الحجز أو الفوترة.'),
                        plain('p', row.source_updated_at ?? '—'), plain('p', row.received_at ?? '—'));
                    output.append(card);
                    if (map && Math.abs(row.latitude) <= 85.05112878) {
                        const popup = document.createElement('div');
                        popup.append(plain('strong', row.name), node('p', 'Unverified partner report', 'تقرير شريك غير متحقق منه'));
                        window.L.marker([row.latitude, row.longitude]).bindPopup(popup).addTo(markers).on('click', () => card.scrollIntoView({block:'nearest'}));
                    }
                    continue;
                }
                card.append(plain('h4', row.name + ' · #' + row.id), plain('p', `${row.country} · ${row.timezone} · ${row.latitude}, ${row.longitude}`),
                    plain('p', row.source), node('p', `Chargers: ${row.charger_count} · mapped connectors: ${row.mapped_connector_count}`,
                        `الشواحن: ${row.charger_count} · الموصلات المرتبطة: ${row.mapped_connector_count}`));
                if (row.company) card.append(plain('p', `${row.company.name} · #${row.company.id} · ${row.company.review_status}`));
                else card.append(node('p', 'No matching company ownership', 'لا توجد ملكية شركة مطابقة'));
                card.append(node('p', 'Physical availability unknown. No controls are granted by this map.', 'التوفر الفعلي غير معروف. لا تمنح الخريطة صلاحية التحكم.'));
                output.append(card);
                if (map && Math.abs(row.latitude) <= 85.05112878) {
                    const popup = document.createElement('div'); popup.append(plain('strong', row.name), node('p', 'Inventory location; physical availability unknown', 'موقع مخزون؛ التوفر الفعلي غير معروف'));
                    const marker = window.L.marker([row.latitude, row.longitude]).bindPopup(popup).addTo(markers);
                    marker.on('click', () => card.scrollIntoView({block: 'nearest'}));
                }
            }
            const pages = document.createElement('nav');
            if (currentPage > 1) pages.append(button('Previous page', 'الصفحة السابقة', () => load(currentPage - 1)));
            if (currentPage < data.last_page) pages.append(button('Next page', 'الصفحة التالية', () => load(currentPage + 1)));
            output.append(pages);
        } catch (error) {
            if (ownEpoch === epoch && ownSequence === sequence && !controller.signal.aborted) {
                erase(); say('Operations inventory could not load. Refresh explicitly to retry.', 'تعذر تحميل مخزون العمليات. أعد التحديث صراحة للمحاولة.');
            }
        }
    }
    function setActor(actor, request) {
        clear(); if (actor?.role !== 'admin') return; api = request;
        root.append(node('p', 'Separate all-company platform inventory and authorized partner reports, 25 locations per page per source. Report filters describe recent simulator evidence as of the search, never physical availability. Coordinates beyond the map projection remain in the list.',
            'مخزون المنصة لجميع الشركات، 25 موقعاً في الصفحة. تصف مرشحات التقارير أدلة المحاكي الحديثة عند البحث وليس التوفر الفعلي. تبقى الإحداثيات خارج إسقاط الخريطة في القائمة.'));
        const form = document.createElement('form'); fields = {};
        const scopeLabel = document.createElement('label'), scope = document.createElement('select');
        scope.name = 'source_scope';
        scope.append(Object.assign(node('option', 'Platform inventory', 'مخزون المنصة'), {value:'platform'}),
            Object.assign(node('option', 'Authorized published partner reports', 'تقارير الشركاء المنشورة والمصرح بها'), {value:'partner'}));
        scopeLabel.append(node('span', 'Inventory source (separate counts)', 'مصدر المخزون (أعداد منفصلة)'), scope);
        form.append(scopeLabel); fields.source_scope = scope;
        for (const [key, en, ar] of [['q','Station name','اسم المحطة'], ['country','Country code','رمز الدولة'], ['company_id','Company ID','معرف الشركة']]) {
            const label = document.createElement('label'), input = document.createElement('input'); input.name = key; input.maxLength = key === 'q' ? 80 : key === 'country' ? 2 : 16;
            label.append(node('span', en, ar), input); form.append(label); fields[key] = input;
        }
        const statusLabel = document.createElement('label'), select = document.createElement('select'); select.name = 'recent_source_status';
        select.append(Object.assign(node('option', 'Any source report', 'أي تقرير مصدر'), {value: ''}));
        const states = {Available:'متاح', Occupied:'مشغول', Preparing:'قيد التجهيز', Charging:'قيد الشحن', SuspendedEV:'متوقف من المركبة', SuspendedEVSE:'متوقف من الشاحن', Finishing:'قيد الإنهاء', Reserved:'محجوز', Unavailable:'غير متاح', Faulted:'عطل'};
        for (const [value, ar] of Object.entries(states)) select.append(Object.assign(node('option', value, ar), {value}));
        statusLabel.append(node('span', 'Recent simulator report (5 minutes)', 'تقرير المحاكي الحديث (5 دقائق)'), select); fields.recent_source_status = select; form.append(statusLabel);
        const scopeEpoch = epoch;
        scope.onchange = () => {
            if (scopeEpoch !== epoch || !api) return;
            erase(); applied = {}; currentPage = 1;
            const partner = scope.value === 'partner';
            fields.country.value = ''; fields.country.maxLength = partner ? 3 : 2;
            fields.company_id.value = ''; fields.company_id.disabled = partner;
            select.value = ''; select.disabled = partner;
            say(partner ? 'Search partner reports using a three-letter location country code. No provider calls.' : 'Search platform inventory using a two-letter country code.',
                partner ? 'ابحث في تقارير الشركاء برمز بلد الموقع من ثلاثة أحرف. لا اتصال بالمزود.' : 'ابحث في مخزون المنصة برمز بلد من حرفين.');
        };
        viewport = document.createElement('input'); viewport.type = 'checkbox'; viewport.disabled = true;
        const viewportLabel = document.createElement('label'); viewportLabel.append(viewport, node('span', 'Search only the current map area', 'البحث في منطقة الخريطة الحالية فقط')); form.append(viewportLabel);
        const submit = node('button', 'Search / refresh inventory', 'بحث / تحديث المخزون'); submit.type = 'submit'; form.append(submit);
        form.onsubmit = event => { event.preventDefault(); load(1, true); }; root.append(form);
        root.append(node('p', 'Enable tiles only if you consent to sending your IP and viewed area to OpenStreetMap. No location lookup is performed. Only the loaded result page is plotted; changing the map does not automatically search.',
            'فعّل الخلفية فقط إذا وافقت على إرسال عنوان الإنترنت والمنطقة المعروضة إلى OpenStreetMap. لا يُحدد موقعك. تُرسم صفحة النتائج المحملة فقط؛ تحريك الخريطة لا يبحث تلقائياً.'));
        canvas = document.createElement('div'); canvas.style.height = '360px'; canvas.hidden = true; canvas.setAttribute('aria-label', 'Admin inventory map / خريطة مخزون المسؤول');
        enable = button('Enable map tiles', 'تفعيل خلفية الخريطة', () => {
            if (map) return;
            if (!window.L) { say('Interactive map is unavailable. Use the inventory list.', 'الخريطة التفاعلية غير متاحة. استخدم قائمة المخزون.'); return; }
            canvas.hidden = false; map = window.L.map(canvas).setView([25,55], 4);
            window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {attribution:'© OpenStreetMap contributors', maxZoom:19}).addTo(map);
            markers = window.L.layerGroup().addTo(map); viewport.disabled = false; enable.hidden = true; disable.hidden = false;
            erase(); say('Map enabled. Search explicitly to plot a result page.', 'تم تفعيل الخريطة. ابحث صراحة لرسم صفحة النتائج.');
        });
        disable = button('Disable map tiles', 'إيقاف خلفية الخريطة', () => { erase(); stopMap(); say('Map disabled. Search to read the list.', 'الخريطة متوقفة. ابحث لقراءة القائمة.'); }); disable.hidden = true;
        status = document.createElement('p'); status.setAttribute('role','status'); status.setAttribute('aria-live','polite'); output = document.createElement('div');
        root.append(enable, disable, canvas, status, output); say('Search to load private inventory.', 'ابحث لتحميل المخزون الخاص.');
    }
    document.addEventListener('visibilitychange', () => { if (document.hidden && api) { erase(); stopMap(); say('Private results cleared. Search again when ready.', 'تم مسح النتائج الخاصة. ابحث مجدداً عندما تكون مستعداً.'); } });
    window.addEventListener('pagehide', clear);
    return {setActor};
})();
