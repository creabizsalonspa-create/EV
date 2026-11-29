import 'dart:async';
import 'package:flutter/material.dart';
import 'reservation_times.dart';
import 'api.dart';

String vendorAgreementTitle(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'ar'
    ? 'اتفاقية الشركة'
    : 'Vendor agreement';

/// Owner review only. Publishing remains in the protected Admin web workflow.
class VendorAgreementsView extends StatefulWidget {
  final EvApi api;
  final int companyId;
  final VoidCallback onExpired;
  const VendorAgreementsView({
    super.key,
    required this.api,
    required this.companyId,
    required this.onExpired,
  });
  @override
  State<VendorAgreementsView> createState() => _VendorAgreementsState();
}

class _VendorAgreementsState extends State<VendorAgreementsView>
    with WidgetsBindingObserver {
  Map<String, dynamic>? data, receipt;
  bool busy = false, accepted = false, foreground = true;
  String? error;
  int generation = 0, page = 1;
  late bool Function() authorized;
  late final EvApi originalApi;
  StreamSubscription<int>? sessionEvents;
  bool retired = false;
  bool get visible => mounted && foreground && !retired &&
      identical(originalApi, widget.api) && authorized();
  String get base => 'vendor-ops/companies/${widget.companyId}/agreement';
  String t(String en, String ar) =>
      Localizations.localeOf(context).languageCode == 'ar' ? ar : en;
  bool current(int epoch) =>
      visible && epoch == generation;
  @override
  void initState() {
    super.initState();
    originalApi = widget.api;
    authorized = originalApi.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    sessionEvents = originalApi.sessionEvents.listen((_) {
      if (mounted && !authorized()) setState(() { retired = true; clear(); });
    });
    if (visible) load();
  }

  void clear() {
    generation++;
    data = null;
    receipt = null;
    error = null;
    busy = false;
    accepted = false;
  }

  @override
  void didUpdateWidget(covariant VendorAgreementsView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.api != widget.api ||
        oldWidget.companyId != widget.companyId) {
      clear();
      page = 1;
      retired = true;
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    foreground = state == AppLifecycleState.resumed;
    if (mounted)
      setState(() {
        if (!foreground) clear();
      });
  }

  @override
  void dispose() {
    generation++;
    sessionEvents?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  void fail(Object e, int epoch) {
    if (!current(epoch)) return;
    setState(
      () => error = t(
        'Unable to complete this request. Refresh the recorded state before continuing.',
        'تعذر إكمال الطلب. حدّث الحالة المسجلة قبل المتابعة.',
      ),
    );
    if (e is ApiException && [401, 419].contains(e.status)) widget.onExpired();
  }

  Future<void> load({int number = 1, String? id}) async {
    if (!visible || number < 1 || number > 100000) return;
    final epoch = ++generation;
    setState(() {
      busy = true;
      error = null;
      data = null;
      receipt = null;
      accepted = false;
    });
    try {
      final raw = await originalApi.request(
        id == null ? base : '$base/receipts/$id',
        query: {if (id == null) 'page': '$number'},
      );
      if (!current(epoch)) return;
      final parsed = Map<String, dynamic>.from(raw as Map);
      if (id != null && (parsed['receipt'] is! Map ||
          parsed['receipt']['id'] != id || parsed['receipt']['company_id'] != widget.companyId ||
          parsed['version'] is! Map || parsed['receipt']['version_id'] != parsed['version']['id'] ||
          parsed['receipt']['version_sha256'] != parsed['version']['sha256'])) {
        throw const FormatException('Foreign agreement receipt.');
      }
      if (id == null) {
        final history = parsed['history'];
        if (history is! Map || history['current_page'] != number ||
            history['last_page'] is! int || history['last_page'] < number ||
            history['last_page'] > 100000 || history['data'] is! List ||
            (parsed['can_accept'] == true && parsed['version'] is! Map)) {
          throw const FormatException('Invalid agreement history.');
        }
      }
      setState(() {
        if (id == null) {
          data = parsed;
          page = number;
        } else {
          receipt = parsed;
        }
      });
    } catch (e) {
      fail(e, epoch);
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  Future<void> accept() async {
    if (!visible ||
        busy ||
        !accepted ||
        data?['can_accept'] != true)
      return;
    final version = Map<String, dynamic>.from(data!['version']);
    final epoch = ++generation;
    setState(() {
      busy = true;
      accepted = false;
      error = null;
    });
    try {
      final result = await originalApi.request(
        '$base/accept',
        method: 'POST',
        body: {
          'version_id': version['id'],
          'sha256': version['sha256'],
          'accepted': true,
        },
      );
      if (!current(epoch)) return;
      if (result is! Map || result['id'] is! String ||
          result['version_id'] != version['id'] || result['sha256'] != version['sha256'] ||
          result['charging_authority_granted'] != false ||
          result['payment_authority_granted'] != false || result['legal_acceptance_verified'] != false) {
        throw const FormatException('Unconfirmed agreement acceptance.');
      }
      await load();
    } catch (e) {
      if (current(epoch)) setState(() => data = null);
      fail(e, epoch);
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  List<Widget> version(Map v) => [
    Text(
      '${v[Localizations.localeOf(context).languageCode == 'ar' ? 'title_ar' : 'title_en']}',
      style: Theme.of(context).textTheme.titleLarge,
    ),
    Text('${v['country']} · ${v['revision']} · ${v['sha256']}'),
    SelectableText(
      '${v[Localizations.localeOf(context).languageCode == 'ar' ? 'body_ar' : 'body_en']}',
    ),
  ];
  @override
  Widget build(BuildContext context) {
    if (!visible)
      return Scaffold(
        appBar: AppBar(title: Text(vendorAgreementTitle(context))),
        body: Center(child: Semantics(liveRegion: true, child: Text(t(
          'Private agreement unavailable. Reopen with the authorized account.',
          'الاتفاقية الخاصة غير متاحة. أعد فتحها بالحساب المخول.',
        )))),
      );
    final value = data, record = receipt, history = value?['history'] as Map?;
    final view = generation;
    bool active() => current(view) && !busy;
    return Scaffold(
      appBar: AppBar(title: Text(vendorAgreementTitle(context))),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(
            t(
              'Recorded agreement evidence does not approve a company, authorize charging or payments, or establish legal acceptance. Only the company owner can accept.',
              'دليل الاتفاقية المسجل لا يعتمد الشركة أو يفوض الشحن أو الدفع ولا يثبت القبول القانوني. يمكن لمالك الشركة فقط الموافقة.',
            ),
          ),
          TextButton(
            onPressed: busy ? null : () { if (active()) load(number: page); },
            child: Text(t('Refresh', 'تحديث')),
          ),
          if (busy) Semantics(liveRegion: true, child: LinearProgressIndicator(
            semanticsLabel: t('Loading agreement', 'جارٍ تحميل الاتفاقية'),
          )),
          if (error != null) Semantics(liveRegion: true, child: Text(error!)),
          if (record != null) ...[
            ...version(record['version'] as Map),
            Text(
              '${record['receipt']['id']} · ${serverEventTime(context, record['receipt']['created_at'])} · ${record['receipt']['version_sha256']}',
            ),
          ],
          if (value != null) ...[
            if (value['version'] is Map)
              ...version(value['version'] as Map)
            else
              Text(
                t(
                  'No agreement is published for this country. Contact the administrator.',
                  'لا توجد اتفاقية منشورة لهذا البلد. تواصل مع المسؤول.',
                ),
              ),
            if (value['acceptance'] != null)
              Text(
                '${t('Accepted', 'تمت الموافقة')} · ${serverEventTime(context, value['acceptance']['created_at'])} · ${value['acceptance']['id']}',
              ),
            if (value['can_accept'] == true) ...[
              CheckboxListTile(
                value: accepted,
                onChanged: busy
                    ? null
                    : (v) { if (active()) setState(() => accepted = v == true); },
                title: Text(
                  t(
                    'I reviewed this exact version and am authorized to accept for this company.',
                    'راجعت هذه النسخة بالتحديد وأنا مخول بالموافقة عن هذه الشركة.',
                  ),
                ),
              ),
              FilledButton(
                onPressed: busy || !accepted ? null : () { if (active()) accept(); },
                child: Text(
                  t(
                    'Accept reviewed agreement',
                    'الموافقة على الاتفاقية المراجعة',
                  ),
                ),
              ),
            ],
            Text(
              t('Acceptance history', 'سجل الموافقات'),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            for (final row in (history?['data'] as List? ?? []))
              ListTile(
                title: Text(
                  '${row['country']} · ${row['revision']} · ${serverEventTime(context, row['created_at'])}',
                ),
                subtitle: Text('${row['version_sha256']}'),
                trailing: TextButton(
                  onPressed: busy ? null : () { if (active()) load(id: '${row['id']}'); },
                  child: Text(t('Read receipt', 'قراءة الإيصال')),
                ),
              ),
            if (history != null)
              Row(
                children: [
                  TextButton(
                    onPressed: busy || page <= 1
                        ? null
                        : () { if (active()) load(number: page - 1); },
                    child: Text(t('Previous', 'السابق')),
                  ),
                  Text('${history['current_page']} / ${history['last_page']}'),
                  TextButton(
                    onPressed: busy || page >= (history['last_page'] as int)
                        ? null
                        : () { if (active()) load(number: page + 1); },
                    child: Text(t('Next', 'التالي')),
                  ),
                ],
              ),
          ],
        ],
      ),
    );
  }
}
