import 'dart:async';
import 'package:flutter/material.dart';

import 'api.dart';
import 'strings.dart';
import 'reservation_times.dart';

String availabilityCommandTitle(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'ar'
    ? 'أوامر إتاحة الشاحن'
    : 'Charger availability commands';

class ChargerAvailabilityView extends StatefulWidget {
  final EvApi api;
  final int companyId, chargerId;
  final VoidCallback onExpired;

  const ChargerAvailabilityView({
    super.key,
    required this.api,
    required this.companyId,
    required this.chargerId,
    required this.onExpired,
  });

  @override
  State<ChargerAvailabilityView> createState() => _ChargerAvailabilityState();
}

class _ChargerAvailabilityState extends State<ChargerAvailabilityView>
    with WidgetsBindingObserver {
  final reason = TextEditingController();
  late bool Function() authorized;
  StreamSubscription<int>? sessionEvents;
  bool get active => mounted && foreground && authorized();
  void subscribe() {
    final api = widget.api;
    sessionEvents = api.sessionEvents.listen((_) {
      if (mounted && identical(api, widget.api) && !authorized()) setState(clear);
    });
  }
  int epoch = 0;
  bool foreground = true, busy = false, canRequest = false;
  ApiPage<Map<String, dynamic>>? operations;
  List<Map<String, dynamic>> connectors = [];
  Map<String, dynamic>? pending;
  Object? error;
  int target = 0;
  String requestedState = 'Inoperative';

  String get path =>
      'vendor-ops/companies/${widget.companyId}/chargers/${widget.chargerId}/availability-operations';

  String t(String english, String arabic) =>
      Localizations.localeOf(context).languageCode == 'ar' ? arabic : english;

  bool current(int generation) =>
      active && generation == epoch;

  @override
  void initState() {
    super.initState();
    authorized = widget.api.sessionFence();
    final state = WidgetsBinding.instance.lifecycleState;
    foreground = state == null || state == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    subscribe();
    if (active) load();
  }

  void clear({bool preservePending = false}) {
    epoch++;
    reason.clear();
    operations = null;
    connectors = [];
    if (!preservePending) pending = null;
    error = null;
    target = 0;
    busy = false;
    canRequest = false;
  }

  @override
  void didUpdateWidget(covariant ChargerAvailabilityView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.api != widget.api ||
        oldWidget.companyId != widget.companyId ||
        oldWidget.chargerId != widget.chargerId) {
      unawaited(sessionEvents?.cancel());
      clear();
      if (!identical(oldWidget.api, widget.api)) authorized = widget.api.sessionFence();
      subscribe();
      if (active) load();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final resumed = state == AppLifecycleState.resumed;
    if (!mounted || foreground == resumed) return;
    setState(() {
      foreground = resumed;
      clear(preservePending: authorized());
    });
    // Require explicit refresh; never replay a command on resume.
  }

  @override
  void dispose() {
    epoch++;
    WidgetsBinding.instance.removeObserver(this);
    unawaited(sessionEvents?.cancel());
    reason.dispose();
    super.dispose();
  }

  Future<void> load([int page = 1]) => run((_) async {
    setState(() { operations = null; canRequest = false; connectors = []; target = 0; });
    await read(page);
  });

  Future<void> read(int page) async {
    final generation = epoch;
    final result = await widget.api.request(path, query: {'page': '$page'});
    if (!current(generation)) return;
    final parsed = ApiPage<Map<String, dynamic>>.fromJson(result, (row) => row);
    final ids = <int>{}, connectorIds = <int>{};
    final rawConnectors = result['connectors'];
    if (parsed.current != page || parsed.last < page || parsed.total < 0 ||
        parsed.items.length > 25 || parsed.items.length > parsed.total ||
        result['can_request'] is! bool || rawConnectors is! List ||
        parsed.items.any((row) => row['id'] is! int || row['id'] <= 0 ||
          !ids.add(row['id'] as int) || row['evidence'] != 'SIMULATED_SOURCE' ||
          row['physical_availability_verified'] != false || row['can_observe'] is! bool) ||
        rawConnectors.any((row) => row is! Map || row['id'] is! int || row['id'] <= 0 ||
          !connectorIds.add(row['id'] as int) || row['connector_number'] is! int || row['connector_number'] <= 0)) {
      throw const FormatException('Invalid simulator availability history.');
    }
    setState(() {
      operations = parsed;
      canRequest = result['can_request'] == true;
      connectors = rawConnectors.map((row) => Map<String, dynamic>.from(row as Map)).toList();
      if (!connectors.any((row) => row['id'] == target)) target = 0;
    });
  }

  Future<void> request() async {
    if (!active || !canRequest || (pending == null && reason.text.trim().length < 10))
      return;
    await run((generation) async {
      pending ??= {
        'connector_id': target == 0 ? null : target,
        'requested_state': requestedState,
        'reason': reason.text.trim(),
        'idempotency_key': operationKey(),
      };
      try {
        await widget.api.request(path, method: 'POST', body: {...pending!});
      } on ApiException catch (e) {
        if (current(generation) && [409, 422].contains(e.status))
          pending = null;
        rethrow;
      }
      if (!current(generation)) return;
      pending = null;
      reason.clear();
      setState(() { operations = null; canRequest = false; connectors = []; target = 0; });
      await read(1);
    });
  }

  Future<void> observe(int id) => run((generation) async {
    await widget.api.request('$path/$id/observe', method: 'POST', body: {});
    if (current(generation)) {
      final page = operations?.current ?? 1;
      setState(() { operations = null; canRequest = false; connectors = []; target = 0; });
      await read(page);
    }
  });

  Future<void> run(Future<void> Function(int generation) action) async {
    if (!active || busy) return;
    final generation = ++epoch;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await action(generation);
    } catch (e) {
      if (current(generation)) {
        setState(() => error = e);
        if (e is ApiException && [401, 419].contains(e.status)) {
          widget.onExpired();
        }
      }
    } finally {
      if (current(generation)) setState(() => busy = false);
    }
  }

  String status(Object? value) => switch (value) {
    'pending' || 'dispatching' => t('Pending', 'قيد الانتظار'),
    'transport_submitted' => t(
      'Awaiting simulator response',
      'بانتظار رد المحاكي',
    ),
    'accepted' => t('Simulator accepted', 'قبله المحاكي'),
    'rejected' => t('Simulator rejected', 'رفضه المحاكي'),
    'scheduled' => t('Simulator scheduled', 'جدوله المحاكي'),
    'not_dispatched' => t('Command was not sent', 'لم يُرسل الأمر'),
    _ => t('Outcome unknown', 'النتيجة غير معروفة'),
  };

  @override
  Widget build(BuildContext context) {
    final page = operations;
    final locked = busy || pending != null;
    final rendered = epoch;
    bool live() => current(rendered) && !busy;
    VoidCallback guard(VoidCallback action) => () { if (live()) action(); };

    return Scaffold(
      appBar: AppBar(title: Text(availabilityCommandTitle(context))),
      body: !foreground || !authorized()
          ? const SizedBox.shrink()
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(
                  t(
                    'Simulator responses do not verify physical charger availability or change station notices.',
                    'لا تؤكد ردود المحاكي إتاحة الشاحن الفعلية ولا تغيّر إشعارات المحطة.',
                  ),
                ),
                if (busy) LinearProgressIndicator(semanticsLabel: t('Loading availability history', 'جارٍ تحميل سجل الإتاحة')),
                if (error != null)
                  Semantics(liveRegion: true, child: Text(EvStrings.of(context).t(errorKey(error!)))),
                TextButton(
                  onPressed: busy ? null : guard(() => load(page?.current ?? 1)),
                  child: Text(t('Refresh', 'تحديث')),
                ),
                if (pending != null) Semantics(liveRegion: true, child: Text(t(
                  'Previous request outcome is uncertain. Retry only the saved request after refreshing.',
                  'نتيجة الطلب السابق غير مؤكدة. أعد محاولة الطلب المحفوظ فقط بعد التحديث.',
                ))),
                if (canRequest) ...[
                  DropdownButton<int>(
                    value: target,
                    isExpanded: true,
                    items: [
                      DropdownMenuItem(
                        value: 0,
                        child: Text(t('Entire charger', 'الشاحن بالكامل')),
                      ),
                      for (final row in connectors)
                        DropdownMenuItem(
                          value: row['id'] as int,
                          child: Text(
                            t(
                              'Connector ${row['connector_number']}',
                              'الموصل ${row['connector_number']}',
                            ),
                          ),
                        ),
                    ],
                    onChanged: locked
                        ? null
                        : (value) { if (live() && pending == null) setState(() => target = value ?? 0); },
                  ),
                  DropdownButton<String>(
                    value: requestedState,
                    isExpanded: true,
                    items: [
                      DropdownMenuItem(
                        value: 'Inoperative',
                        child: Text(t('Inoperative', 'إيقاف')),
                      ),
                      DropdownMenuItem(
                        value: 'Operative',
                        child: Text(t('Operative', 'تشغيل')),
                      ),
                    ],
                    onChanged: locked
                        ? null
                        : (value) { if (live() && pending == null) setState(() => requestedState = value ?? 'Inoperative'); },
                  ),
                  TextField(
                    controller: reason,
                    enabled: !locked,
                    maxLength: 500,
                    decoration: InputDecoration(
                      labelText: t('Reason', 'السبب'),
                      helperText: t(
                        'At least 10 characters',
                        '10 أحرف على الأقل',
                      ),
                    ),
                    onChanged: (_) { if (live() && pending == null) setState(() {}); },
                  ),
                  FilledButton(
                    onPressed:
                        busy ||
                            (pending == null && reason.text.trim().length < 10)
                        ? null
                        : guard(() { request(); }),
                    child: Text(
                      pending == null
                          ? t(
                              'Request simulated availability change',
                              'طلب تغيير الإتاحة في المحاكي',
                            )
                          : t('Retry saved request', 'إعادة الطلب المحفوظ'),
                    ),
                  ),
                ],
                for (final row in page?.items ?? <Map<String, dynamic>>[])
                  if (row['evidence'] == 'SIMULATED_SOURCE' &&
                      row['physical_availability_verified'] == false)
                    ListTile(
                      title: Text('#${row['id']} · ${status(row['status'])}'),
                      subtitle: Text(serverEventTime(context, row['created_at'])),
                      trailing: row['can_observe'] == true && row['id'] is int
                          ? TextButton(
                              onPressed: busy
                                  ? null
                                  : guard(() => observe(row['id'] as int)),
                              child: Text(t('Check response', 'تحقق من الرد')),
                            )
                          : null,
                    ),
                if (page != null && page.current > 1)
                  TextButton(
                    onPressed: busy ? null : guard(() => load(page.current - 1)),
                    child: Text(t('Previous', 'السابق')),
                  ),
                if (page != null && page.current < page.last)
                  TextButton(
                    onPressed: busy ? null : guard(() => load(page.current + 1)),
                    child: Text(t('Next', 'التالي')),
                  ),
              ],
            ),
    );
  }
}
