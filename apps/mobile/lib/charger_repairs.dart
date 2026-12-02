import 'dart:async';
import 'package:flutter/material.dart';
import 'api.dart';
import 'charger_logs.dart';
import 'strings.dart';
import 'reservation_times.dart' show serverEventTime;

class ChargerRepairsView extends StatefulWidget {
  final EvApi api;
  final int companyId, chargerId;
  final int? initialAlertId, initialOrderId;
  final VoidCallback onExpired;
  const ChargerRepairsView({
    super.key,
    required this.api,
    required this.companyId,
    required this.chargerId,
    required this.onExpired,
    this.initialAlertId,
    this.initialOrderId,
  });
  @override
  State<ChargerRepairsView> createState() => _RepairsState();
}

class _RepairsState extends State<ChargerRepairsView> with WidgetsBindingObserver {
  Map<String, dynamic>? data, pending;
  Object? error;
  bool busy = false, confirming = false, foreground = true;
  late bool Function() owner;
  StreamSubscription<int>? sessionEvents;
  bool get active => mounted && foreground && owner();
  bool current(int epoch) => active && generation == epoch;
  void subscribe() {
    final api = widget.api;
    sessionEvents = api.sessionEvents.listen((_) {
      if (mounted && identical(api, widget.api) && !owner()) setState(() => redact());
    });
  }
  void redact({bool preservePending = false}) {
    generation++;
    data = null;
    if (!preservePending) pending = null;
    alert.clear();
    error = null;
    busy = confirming = false;
  }
  int generation = 0, page = 1;
  bool initialFocusPending = true;
  final alert = TextEditingController();
  String get path =>
      'vendor-ops/companies/${widget.companyId}/chargers/${widget.chargerId}/repair-orders';
  String tr(String en, String ar) =>
      Localizations.localeOf(context).languageCode == 'ar' ? ar : en;
  String stateLabel(String state) => switch (state) {
    'open' => tr('Repair open', 'الإصلاح مفتوح'),
    'in_progress' => tr('Repair in progress', 'الإصلاح قيد التنفيذ'),
    'review' => tr('Repair awaiting review', 'الإصلاح بانتظار المراجعة'),
    'closed' => tr('Repair review closed', 'أُغلقت مراجعة الإصلاح'),
    _ => tr('Repair state unavailable', 'حالة الإصلاح غير متاحة'),
  };
  @override
  void initState() {
    super.initState();
    owner = widget.api.sessionFence();
    final state = WidgetsBinding.instance.lifecycleState;
    foreground = state == null || state == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    subscribe();
    if (active) {
      alert.text = widget.initialAlertId?.toString() ?? "";
      load();
    }
  }

  @override
  void didUpdateWidget(covariant ChargerRepairsView old) {
    super.didUpdateWidget(old);
    if (old.api != widget.api ||
        old.companyId != widget.companyId ||
        old.chargerId != widget.chargerId ||
        old.initialOrderId != widget.initialOrderId ||
        old.initialAlertId != widget.initialAlertId) {
      redact();
      if (!identical(old.api, widget.api)) {
        unawaited(sessionEvents?.cancel());
        owner = widget.api.sessionFence();
        subscribe();
      }
      page = 1;
      initialFocusPending = true;
      if (active) {
        alert.text = widget.initialAlertId?.toString() ?? '';
        load();
      }
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final resumed = state == AppLifecycleState.resumed;
    if (!mounted || resumed == foreground) return;
    setState(() {
      foreground = resumed;
      redact(preservePending: owner());
    });
  }

  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    unawaited(sessionEvents?.cancel());
    alert.dispose();
    super.dispose();
  }

  void failed(Object e) {
    error = e;
    if (e is ApiException && [401, 403, 404, 419].contains(e.status)) {
      data = null;
      pending = null;
      alert.clear();
      if ([401, 419].contains(e.status)) widget.onExpired();
    }
  }

  Future<void> load() async {
    if (!active || busy || confirming) return;
    final epoch = ++generation;
    setState(() {
      busy = true;
      data = null;
      error = null;
    });
    try {
      final focusId = initialFocusPending ? widget.initialOrderId : null;
      final result = await widget.api.request(path, query: {
        'page': '$page',
        if (focusId != null) 'focus_order_id': '$focusId',
      });
      if (!current(epoch)) return;
      if (focusId != null) {
        final focused = result['focus_page'];
        if (focused is! int || focused < 1 || result['current_page'] != focused) {
          throw const FormatException('Repair order focus not confirmed');
        }
        page = focused;
      }
      initialFocusPending = false;
      if (result['commands_sent'] != false ||
          result['capacity_changed'] != false ||
          result['physical_repair_verified'] != false ||
          result['can_manage'] is! bool ||
          result['data'] is! List)
        throw const FormatException('Unexpected repair capability');
      setState(() => data = Map<String, dynamic>.from(result));
    } catch (e) {
      if (current(epoch)) setState(() => failed(e));
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  Future<String?> note() async {
    return showDialog<String>(
      context: context,
      builder: (_) =>
          _RepairNote(ar: Localizations.localeOf(context).languageCode == 'ar'),
    );
  }

  Future<void> change(int alertId, int version, String state) async {
    if (!active || busy || confirming || pending != null || data?['can_manage'] != true) return;
    final epoch = generation;
    setState(() => confirming = true);
    String? text;
    try { text = await note(); }
    finally { if (current(epoch)) setState(() => confirming = false); }
    if (!current(epoch) ||
        text == null ||
        busy ||
        pending != null)
      return;
    pending = {
      'request_key': operationKey(),
      'alert_id': alertId,
      'expected_version': version,
      'state': state,
      'note': text,
    };
    await send();
  }

  Future<void> send() async {
    if (!active || busy || confirming || pending == null || data?['can_manage'] != true) return;
    final epoch = ++generation;
    final intent = Map<String, dynamic>.from(pending!);
    setState(() { busy = true; error = null; });
    var acknowledged = false;
    try {
      await widget.api.request(path, method: 'POST', body: intent);
      if (!current(epoch)) return;
      pending = null;
      acknowledged = true;
    } catch (e) {
      if (current(epoch)) setState(() => failed(e));
    } finally {
      if (current(epoch)) {
        setState(() { busy = false; data = null; });
        if (acknowledged) await load();
      }
    }
  }

  Future<void> history(int id) async {
    if (!active || busy || confirming) return;
    final epoch = ++generation;
    final api = widget.api, historyPath = '$path/$id/history';
    setState(() => busy = true);
    try {
      final result = await widget.api.request(
        historyPath,
        query: {'page': '1'},
      );
      if (!current(epoch)) return;
      await Navigator.of(context).push(
        MaterialPageRoute<void>(
          builder: (_) => current(epoch) && identical(api, widget.api) ? _RepairHistory(
            api: api,
            path: historyPath,
            initial: Map<String, dynamic>.from(result),
            onExpired: widget.onExpired,
          ) : const Scaffold(body: SizedBox.shrink()),
        ),
      );
    } catch (e) {
      if (current(epoch)) setState(() => failed(e));
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final locked = busy || confirming;
    final rendered = generation;
    VoidCallback guard(VoidCallback action) => () { if (current(rendered) && !busy && !confirming) action(); };
    final manage = active && data?['can_manage'] == true && !locked && pending == null;
    if (!active) return Scaffold(appBar: AppBar(title: Text(tr('Repair work orders', 'أوامر الإصلاح'))), body: Center(child: Text(tr('Private repair history hidden', 'سجل الإصلاح الخاص مخفي'))));
    return Scaffold(
      appBar: AppBar(title: Text(tr('Repair work orders', 'أوامر الإصلاح'))),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(
            tr(
              'Repair documentation does not release charging capacity or verify physical repair.',
              'توثيق الإصلاح لا يحرر سعة الشحن ولا يثبت الإصلاح الفعلي.',
            ),
          ),
          if (busy) LinearProgressIndicator(semanticsLabel: tr('Loading repair history', 'جارٍ تحميل سجل الإصلاح')),
          if (error != null) Semantics(liveRegion: true, child: Text(EvStrings.of(context).t(errorKey(error!)))),
          TextButton(
            onPressed: locked ? null : guard(() => load()),
            child: Text(tr('Refresh', 'تحديث')),
          ),
          if (pending != null) ...[
            Text(
              tr(
                'Repair update uncertain. Resolve the original request before another update.',
                'تحديث الإصلاح غير مؤكد. تحقّق من الطلب الأصلي قبل تحديث آخر.',
              ),
            ),
            TextButton(
              onPressed: locked || data?['can_manage'] != true ? null : guard(() => send()),
              child: Text(
                tr(
                  'Resolve original repair update',
                  'تحقق من تحديث الإصلاح الأصلي',
                ),
              ),
            ),
            TextButton(
              onPressed: locked || data == null
                  ? null
                  : guard(() => setState(() => pending = null)),
              child: Text(
                tr(
                  'Clear pending form after reviewing repair history',
                  'مسح النموذج المعلق بعد مراجعة سجل الإصلاح',
                ),
              ),
            ),
          ],
          if (manage) ...[
            TextField(
              controller: alert,
              keyboardType: TextInputType.number,
              decoration: InputDecoration(
                labelText: tr('Fault alert number', 'رقم تنبيه العطل'),
              ),
            ),
            TextButton(
              onPressed: guard(() {
                final id = int.tryParse(alert.text);
                if (id != null && id > 0) change(id, 0, 'open');
              }),
              child: Text(tr('Open repair work order', 'فتح أمر إصلاح')),
            ),
          ],
          for (final row in data?['data'] as List? ?? [])
            Card(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('#${row['id']} · ${row['alert_id']}'),
                    Text(stateLabel(row['state'] as String)),
                    Text(
                      row['recovery_observation_id'] != null
                          ? tr(
                              'Source recovery observed',
                              'تم رصد تعافي المصدر',
                            )
                          : tr(
                              'Source recovery not observed',
                              'لم يُرصد تعافي المصدر',
                            ),
                    ),
                    TextButton(
                      onPressed: locked ? null : guard(() => history(row['id'] as int)),
                      child: Text(tr('Repair history', 'سجل الإصلاح')),
                    ),
                    TextButton(
                      onPressed: locked
                          ? null
                          : guard(() => Navigator.of(context).push(
                              MaterialPageRoute<void>(
                                builder: (_) => current(rendered) ? ChargerLogsView(
                                  api: widget.api,
                                  companyId: widget.companyId,
                                  chargerId: widget.chargerId,
                                  repairOrderId: row['id'] as int,
                                  onExpired: widget.onExpired,
                                ) : const Scaffold(body: SizedBox.shrink()),
                              ),
                            )),
                      child: Text(tr('Diagnostic files', 'ملفات التشخيص')),
                    ),
                    if (manage)
                      for (final target in switch (row['state']) {
                        'open' => ['in_progress'],
                        'in_progress' => ['review', 'open'],
                        'review' => [
                          'in_progress',
                          if (row['recovery_observation_id'] != null) 'closed',
                        ],
                        'closed' => ['open'],
                        _ => <String>[],
                      })
                        TextButton(
                          onPressed: guard(() => change(
                            row['alert_id'] as int,
                            row['version'] as int,
                            target,
                          )),
                          child: Text(stateLabel(target)),
                        ),
                  ],
                ),
              ),
            ),
          if (data != null)
            Row(
              children: [
                TextButton(
                  onPressed: locked || page <= 1
                      ? null
                      : guard(() {
                          page--;
                          load();
                        }),
                  child: Text(tr('Previous', 'السابق')),
                ),
                Text('$page / ${data!['last_page']}'),
                TextButton(
                  onPressed: locked || page >= (data!['last_page'] as int)
                      ? null
                      : guard(() {
                          page++;
                          load();
                        }),
                  child: Text(tr('Next', 'التالي')),
                ),
              ],
            ),
        ],
      ),
    );
  }
}

class _RepairHistory extends StatefulWidget {
  final EvApi api;
  final String path;
  final Map<String, dynamic> initial;
  final VoidCallback onExpired;
  const _RepairHistory({
    required this.api,
    required this.path,
    required this.initial,
    required this.onExpired,
  });
  @override
  State<_RepairHistory> createState() => _HistoryState();
}

class _HistoryState extends State<_RepairHistory> with WidgetsBindingObserver {
  late Map<String, dynamic> data = widget.initial;
  late bool Function() owner;
  StreamSubscription<int>? sessionEvents;
  bool foreground = true;
  int generation = 0;
  bool get active => mounted && foreground && owner();
  @override
  void initState() {
    super.initState();
    owner = widget.api.sessionFence();
    final state = WidgetsBinding.instance.lifecycleState;
    foreground = state == null || state == AppLifecycleState.resumed;
    if (!foreground) data = {};
    WidgetsBinding.instance.addObserver(this);
    sessionEvents = widget.api.sessionEvents.listen((_) {
      if (mounted && !owner()) setState(redact);
    });
  }
  void redact() { generation++; data = {}; busy = false; error = null; }
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (!mounted) return;
    setState(() { foreground = state == AppLifecycleState.resumed; if (!foreground) redact(); });
  }
  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    unawaited(sessionEvents?.cancel());
    super.dispose();
  }
  bool busy = false;
  Object? error;
  Future<void> load(int page) async {
    if (!active || busy || page < 1) return;
    final epoch = ++generation;
    setState(() {
      busy = true;
      data = {};
      error = null;
    });
    try {
      final value = await widget.api.request(
        widget.path,
        query: {'page': '$page'},
      );
      if (active && generation == epoch) setState(() => data = Map<String, dynamic>.from(value));
    } catch (e) {
      if (active && generation == epoch) {
        setState(() => error = e);
        if (e is ApiException && [401, 419].contains(e.status))
          widget.onExpired();
      }
    } finally {
      if (active && generation == epoch) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final rendered = generation;
    if (!active) return Scaffold(appBar: AppBar(title: Text(ar ? 'سجل الإصلاح' : 'Repair history')), body: const SizedBox.shrink());
    return Scaffold(
      appBar: AppBar(title: Text(ar ? 'سجل الإصلاح' : 'Repair history')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (busy) const LinearProgressIndicator(),
          if (error != null) Text(EvStrings.of(context).t(errorKey(error!))),
          for (final row in data['data'] as List? ?? []) ...[
            Text('#${row['version']} · ${serverEventTime(context, row['created_at'])}'),
            Text(row['note'] as String),
          ],
          if (data['current_page'] != null)
            Row(
              children: [
                TextButton(
                  onPressed: busy || data['current_page'] <= 1
                      ? null
                      : () { if (active && generation == rendered) load((data['current_page'] as int) - 1); },
                  child: Text(ar ? 'السابق' : 'Previous'),
                ),
                TextButton(
                  onPressed: busy || data['current_page'] >= data['last_page']
                      ? null
                      : () { if (active && generation == rendered) load((data['current_page'] as int) + 1); },
                  child: Text(ar ? 'التالي' : 'Next'),
                ),
              ],
            ),
        ],
      ),
    );
  }
}

class _RepairNote extends StatefulWidget {
  final bool ar;
  const _RepairNote({required this.ar});
  @override
  State<_RepairNote> createState() => _RepairNoteState();
}

class _RepairNoteState extends State<_RepairNote> {
  final input = TextEditingController();
  @override
  void dispose() {
    input.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: Text(widget.ar ? 'ملاحظة الإصلاح' : 'Repair note'),
    content: TextField(
      controller: input,
      maxLength: 2000,
      minLines: 2,
      maxLines: 5,
      onChanged: (_) => setState(() {}),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: Text(widget.ar ? 'إلغاء' : 'Cancel'),
      ),
      TextButton(
        onPressed: input.text.trim().length < 10
            ? null
            : () => Navigator.pop(context, input.text.trim()),
        child: Text(widget.ar ? 'حفظ' : 'Save'),
      ),
    ],
  );
}
