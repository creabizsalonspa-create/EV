import 'dart:async';
import 'package:flutter/material.dart';
import 'api.dart';
import 'strings.dart';

/// Select source evidence only. This screen never creates or approves a refund.
class SourceCreditPickerView extends StatefulWidget {
  final EvApi api;
  final int invoiceId;
  final bool requireFullReversal;
  final VoidCallback onExpired;
  const SourceCreditPickerView({
    super.key,
    required this.api,
    required this.invoiceId,
    required this.onExpired,
    this.requireFullReversal = false,
  });
  @override
  State<SourceCreditPickerView> createState() => _SourceCreditPickerState();
}

class _SourceCreditPickerState extends State<SourceCreditPickerView>
    with WidgetsBindingObserver {
  late bool Function() current;
  ApiPage<Map<String, dynamic>>? page;
  bool busy = false, hidden = false, foreground = true, retired = false;
  StreamSubscription<int>? sessionEvents;
  late final EvApi originalApi;
  bool get visible => mounted && foreground && !retired &&
      identical(originalApi, widget.api) && current();
  bool active(int view) => visible && generation == view;
  void clearPrivate() {
    generation++;
    page = null;
    error = null;
    busy = false;
    hidden = true;
  }
  int generation = 0;
  Object? error;
  String t(String en, String ar) =>
      Localizations.localeOf(context).languageCode == 'ar' ? ar : en;
  @override
  void initState() {
    super.initState();
    originalApi = widget.api;
    current = originalApi.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    hidden = !foreground;
    WidgetsBinding.instance.addObserver(this);
    sessionEvents = originalApi.sessionEvents.listen((_) {
      if (mounted && !current()) setState(() {
        retired = true;
        clearPrivate();
      });
    });
    if (visible) load();
  }

  @override
  void didUpdateWidget(covariant SourceCreditPickerView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.api, widget.api) ||
        oldWidget.invoiceId != widget.invoiceId ||
        oldWidget.requireFullReversal != widget.requireFullReversal) {
      retired = true;
      clearPrivate();
    }
  }

  @override
  void dispose() {
    generation++;
    page = null;
    sessionEvents?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (!mounted) return;
    setState(() {
      foreground = state == AppLifecycleState.resumed;
      if (!foreground) clearPrivate();
    });
  }

  Future<void> load({int number = 1}) async {
    if (!visible || busy || number < 1 || number > 100000) return;
    final epoch = ++generation;
    final invoice = widget.invoiceId;
    final fullReversal = widget.requireFullReversal;
    setState(() {
      page = null;
      busy = true;
      hidden = false;
      error = null;
    });
    try {
      final result = await originalApi.request(
        'finance/invoices/$invoice/source-credits',
        query: {
          'page': '$number',
          if (fullReversal) 'full_reversal': '1',
        },
      );
      if (!active(epoch)) return;
      if (result['schema_version'] != 1 ||
          result['invoice_id'] != invoice ||
          result['financial_authority'] != false ||
          result['automatic_refund'] != false) {
        throw const ApiException(502, 'Unverified credit source list.');
      }
      final parsed = ApiPage.fromJson(result, (row) => row);
      final ids = <int>{};
      if (parsed.current != number || parsed.last < number ||
          parsed.last > 100000 || parsed.total < parsed.items.length ||
          (parsed.total == 0 && parsed.last != 1) ||
          parsed.items.any((row) => row['id'] is! int || row['id'] < 1 ||
              !ids.add(row['id'] as int) || row['external_id'] is! String ||
              row['evidence'] is! Map ||
              row['evidence']['invoice_id'] != invoice ||
              row['evidence']['credit_record_id'] != row['id'] ||
              row['evidence']['financial_authority'] != false ||
              row['evidence']['automatic_refund'] != false)) {
        throw const FormatException('Inconsistent source credits.');
      }
      setState(() => page = parsed);
    } catch (e) {
      if (active(epoch)) {
        setState(() => error = e);
        if (e is ApiException && [401, 419].contains(e.status))
          widget.onExpired();
      }
    } finally {
      if (active(epoch)) setState(() => busy = false);
      else if (mounted && epoch == generation && !current()) setState(clearPrivate);
    }
  }

  bool selectable(Map<String, dynamic> row) {
    final evidence = row['evidence'];
    return visible && !hidden &&
        row['id'] is int &&
        (row['id'] as int) > 0 &&
        row['available_for_review'] == true &&
        (!widget.requireFullReversal ||
            row['full_reversal_source_match'] == true) &&
        evidence is Map &&
        evidence['schema_version'] == 1 &&
        evidence['invoice_id'] == widget.invoiceId &&
        evidence['credit_record_id'] == row['id'] &&
        evidence['status'] == 'source_reference_matched' &&
        evidence['financial_authority'] == false &&
        evidence['automatic_refund'] == false;
  }

  @override
  Widget build(BuildContext c) {
    final view = generation;
    return Scaffold(
    appBar: AppBar(
      title: Text(
        t('Partner credit references', 'مراجع الإشعارات الدائنة للشريك'),
      ),
    ),
    body: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          t(
            'These references match this invoice’s original partner CDR. Reported costs are evidence only. A refund still requires captured funds and manual review.',
            'تطابق هذه المراجع سجل الشحن الأصلي للشريك في هذه الفاتورة. التكاليف المبلغة أدلة فقط. يظل الاسترداد مشروطاً بأموال محصلة ومراجعة يدوية.',
          ),
        ),
        if (!visible) Semantics(liveRegion: true, child: Text(t(
          'Private credit references unavailable. Reopen the invoice.',
          'مراجع الإشعارات الدائنة الخاصة غير متاحة. أعد فتح الفاتورة.',
        ))),
        if (visible) ...[
        if (busy) Semantics(liveRegion: true, child: LinearProgressIndicator(
          semanticsLabel: t('Loading credit references', 'جارٍ تحميل مراجع الإشعارات الدائنة'),
        )),
        if (error != null) Semantics(liveRegion: true, child: Text(EvStrings.of(c).t(errorKey(error!)))),
        if (hidden)
          Text(
            t(
              'References hidden. Refresh to reload.',
              'تم إخفاء المراجع. حدّث لإعادة تحميلها.',
            ),
          ),
        TextButton(
          onPressed: busy ? null : () { if (active(view)) load(); },
          child: Text(t('Refresh', 'تحديث')),
        ),
        TextButton(
          onPressed: busy || hidden ? null : () { if (active(view) && !busy && !hidden) Navigator.pop(c, 0); },
          child: Text(
            t(
              'Continue without source credit',
              'المتابعة دون إشعار دائن من المصدر',
            ),
          ),
        ),
        if (!hidden) ...[
          if (page != null && page!.items.isEmpty)
            Text(
              t(
                'No matching source credits',
                'لا توجد إشعارات دائنة مطابقة من المصدر',
              ),
            ),
          for (final row in page?.items ?? <Map<String, dynamic>>[])
            Card(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('${row['external_id']}'),
                    if (row['existing_refund_state'] != null)
                      Text(
                        t(
                          'Already linked to a refund review',
                          'مرتبط مسبقاً بمراجعة استرداد',
                        ),
                      ),
                    if (row['evidence'] is Map)
                      Text(
                        '${row['evidence']['currency'] ?? ''} · ${row['evidence']['reported_cost']?['excl_vat'] ?? '—'} ${t('reported excluding VAT', 'مبلغ مبلغ عنه دون ضريبة')}',
                      ),
                    OutlinedButton(
                      onPressed: busy || !selectable(row)
                          ? null
                          : () { if (active(view) && !busy && selectable(row)) Navigator.pop(c, row['id'] as int); },
                      child: Text(
                        t(
                          'Select credit reference',
                          'اختيار مرجع الإشعار الدائن',
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          if ((page?.current ?? 1) > 1)
            TextButton(
              onPressed: busy ? null : () { if (active(view) && !busy) load(number: page!.current - 1); },
              child: Text(t('Previous', 'السابق')),
            ),
          if ((page?.current ?? 1) < (page?.last ?? 1))
            TextButton(
              onPressed: busy ? null : () { if (active(view) && !busy) load(number: page!.current + 1); },
              child: Text(t('Next', 'التالي')),
            ),
        ],
        ],
      ],
    ),
  );
  }
}
