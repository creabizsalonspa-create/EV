import 'package:flutter/material.dart';
import 'api.dart';
import 'reservation_times.dart';

/// Generic notice consent and private handoff history. No client-triggered send.
class NotificationEmailView extends StatefulWidget {
  final EvApi api;
  final VoidCallback onExpired;
  const NotificationEmailView({
    super.key,
    required this.api,
    required this.onExpired,
  });
  @override
  State<NotificationEmailView> createState() => _NotificationEmailState();
}

class _NotificationEmailState extends State<NotificationEmailView>
    with WidgetsBindingObserver {
  late bool Function() authorized;
  Map<String, dynamic>? preference, history;
  bool foreground = true, busy = false, consent = false, incidentConsent = false;
  String? error;
  int generation = 0, page = 1;
  String t(String en, String ar) =>
      Localizations.localeOf(context).languageCode == 'ar' ? ar : en;
  bool current(int n) =>
      mounted && foreground && authorized() && generation == n;
  @override
  void initState() {
    super.initState();
    authorized = widget.api.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    // A newly mounted page can already be inactive before it observes events.
    // No account-specific read is permitted until an explicit foreground refresh.
    foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    if (foreground) load();
  }

  void clear() {
    generation++;
    preference = null;
    history = null;
    consent = false;
    incidentConsent = false;
    busy = false;
    error = null;
    page = 1;
  }

  @override
  void didUpdateWidget(covariant NotificationEmailView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.api != widget.api || !authorized()) {
      // The API instance may be retained across logout/new login. Never reuse
      // a previous account's receipts, consent or session fence on rebuild.
      clear();
      authorized = widget.api.sessionFence();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (!mounted) return;
    final resumed = state == AppLifecycleState.resumed;
    if (resumed == foreground) return;
    setState(() {
      foreground = resumed;
      if (!resumed) clear();
    });
  }

  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  void fail(Object e, int n) {
    if (!current(n)) return;
    setState(() {
      preference = null;
      history = null;
      consent = false;
      incidentConsent = false;
      error = t(
        'Outcome unavailable. Refresh before another change.',
        'النتيجة غير متاحة. حدّث قبل إجراء تغيير آخر.',
      );
    });
    if (e is ApiException && [401, 419].contains(e.status)) widget.onExpired();
  }

  Future<void> load({int number = 1}) async {
    if (!foreground || !authorized() || busy) return;
    if (number < 1 || number > 100000) {
      setState(() {
        preference = null;
        history = null;
        error = t(
          'Invalid history page. Refresh from the beginning.',
          'صفحة السجل غير صالحة. حدّث من البداية.',
        );
      });
      return;
    }
    final n = ++generation;
    setState(() {
      busy = true;
      preference = null;
      history = null;
      consent = false;
      incidentConsent = false;
      error = null;
    });
    try {
      final results = await Future.wait([
        widget.api.request('notifications/email'),
        widget.api.request(
          'notifications/email/history',
          query: {'page': '$number'},
        ),
      ]);
      if (!current(n)) return;
      final p = Map<String, dynamic>.from(results[0]);
      final h = Map<String, dynamic>.from(results[1]);
      final receipts = h['receipts'];
      const incidentFields = [
        'incident_available',
        'incident_enabled',
        'incident_consent_current',
      ];
      final invalidIncident = incidentFields.any(p.containsKey) &&
          (!incidentFields.every((key) => p[key] is bool) ||
              (p['incident_consent_current'] == true &&
                  (p['incident_available'] != true ||
                      p['incident_enabled'] != true ||
                      p['consent_current'] != true)));
      if (invalidIncident ||
          p['revision'] is! String ||
          !RegExp(r'^(0|[1-9][0-9]{0,18})$').hasMatch(p['revision']) ||
          p['enabled'] is! bool ||
          p['consent_current'] is! bool ||
          p['configured'] is! bool ||
          p['verified_email_required'] is! bool ||
          h['delivery_confirmed'] != false ||
          h['automatic_retry'] != false ||
          receipts is! Map ||
          receipts['data'] is! List ||
          (receipts['data'] as List).length > 25 ||
          receipts['current_page'] is! int ||
          receipts['last_page'] is! int ||
          receipts['current_page'] != number ||
          (receipts['last_page'] as int) < number ||
          (receipts['last_page'] as int) > 100000 ||
          (receipts['data'] as List).any(
            (row) =>
                row is! Map ||
                row['state'] is! String ||
                (row['state'] as String).length > 64 ||
                row['created_at'] is! String ||
                (row['created_at'] as String).length > 80 ||
                (row['evidence'] != null &&
                    (row['evidence'] is! String ||
                        (row['evidence'] as String).length > 2000)),
          ))
        throw const FormatException();
      setState(() {
        preference = p;
        history = Map<String, dynamic>.from(receipts);
        page = number;
      });
    } catch (e) {
      fail(e, n);
    } finally {
      if (current(n)) setState(() => busy = false);
    }
  }

  Future<void> save(bool enabled, {bool? incidentEnabled, int? rendered}) async {
    if (!foreground ||
        !authorized() ||
        busy ||
        preference == null ||
        (rendered != null && rendered != generation) ||
        (incidentEnabled == null && enabled && !consent) ||
        (incidentEnabled != null && preference!['consent_current'] != true) ||
        (incidentEnabled == true && (!incidentConsent || preference!['incident_available'] != true)))
      return;
    final revision = preference!['revision'];
    final n = ++generation;
    setState(() {
      busy = true;
      consent = false;
      incidentConsent = false;
      error = null;
    });
    var success = false;
    try {
      await widget.api.request(
        'notifications/email',
        method: 'PUT',
        body: {
          'enabled': enabled,
          'confirmed': enabled,
          'expected_revision': revision,
          if (incidentEnabled != null) 'incident_enabled': incidentEnabled,
        },
      );
      if (!current(n)) return;
      success = true;
    } catch (e) {
      fail(e, n);
    } finally {
      if (current(n)) setState(() => busy = false);
    }
    if (success && current(n)) await load();
  }

  String stateLabel(Object? state) => switch (state) {
    'queued' => t('Queued', 'في الانتظار'),
    'claimed' => t(
      'Claimed; review if interrupted',
      'تم الحجز؛ راجع عند الانقطاع',
    ),
    'handed_off' => t(
      'Transport accepted; delivery unconfirmed',
      'قبله النقل؛ التسليم غير مؤكد',
    ),
    'outcome_unknown' => t(
      'Outcome unknown; no automatic retry',
      'نتيجة غير معروفة؛ لا إعادة تلقائية',
    ),
    'cancelled' => t('Cancelled', 'ملغى'),
    _ => t('Review required', 'تلزم المراجعة'),
  };
  @override
  Widget build(BuildContext context) {
    final p = preference;
    final rendered = generation;
    return Scaffold(
      appBar: AppBar(
        title: Text(t('Email activity notices', 'إشعارات النشاط بالبريد')),
      ),
      body: !foreground
          ? const SizedBox.shrink()
          : !authorized()
          ? Center(child: Text(t('Sign in again.', 'سجّل الدخول مجددًا.')))
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(
                  t(
                    'Optional generic notices to your verified account email. New unread activity only, at most once every 15 minutes. Details stay in your account. Delivery is never confirmed by transport acceptance.',
                    'إشعارات عامة اختيارية لبريد حسابك الموثق للنشاط الجديد غير المقروء فقط، بحد أقصى مرة كل 15 دقيقة. تبقى التفاصيل في الحساب. قبول النقل لا يؤكد التسليم.',
                  ),
                ),
                if (busy)
                  LinearProgressIndicator(
                    semanticsLabel: t(
                      'Loading email notice preferences and history',
                      'جارٍ تحميل إعدادات إشعارات البريد وسجل النقل',
                    ),
                  ),
                if (error != null)
                  Semantics(liveRegion: true, child: Text(error!)),
                OutlinedButton(
                  onPressed: busy ? null : () => load(number: page),
                  child: Text(t('Refresh', 'تحديث')),
                ),
                if (p != null) ...[
                  Text(
                    p['consent_current'] == true
                        ? t(
                            'Enabled with current consent',
                            'مفعّل بالموافقة الحالية',
                          )
                        : t(
                            'No current delivery consent',
                            'لا توجد موافقة إرسال حالية',
                          ),
                  ),
                  if (p['configured'] != true)
                    Text(
                      t(
                        'Server delivery is not configured.',
                        'الإرسال غير مهيأ على الخادم.',
                      ),
                    ),
                  if (p['verified_email_required'] == true)
                    Text(
                      t(
                        'Verify your account email before enabling.',
                        'وثّق بريد حسابك قبل التفعيل.',
                      ),
                    ),
                  if (p['enabled'] == true)
                    OutlinedButton(
                      onPressed: busy ? null : () => save(false, rendered: rendered),
                      child: Text(
                        t('Disable email notices', 'تعطيل إشعارات البريد'),
                      ),
                    ),
                  if (p['consent_current'] != true &&
                      p['configured'] == true &&
                      p['verified_email_required'] != true) ...[
                    CheckboxListTile(
                      value: consent,
                      onChanged: busy
                          ? null
                          : (value) => setState(() => consent = value == true),
                      title: Text(
                        t(
                          'I consent to generic email activity notices.',
                          'أوافق على إشعارات النشاط العامة بالبريد.',
                        ),
                      ),
                    ),
                    FilledButton(
                      onPressed: busy || !consent ? null : () => save(true, rendered: rendered),
                      child: Text(t('Enable with consent', 'تفعيل بالموافقة')),
                    ),
                  ],
                  if (p['consent_current'] == true &&
                      (p['incident_available'] == true ||
                          p['incident_enabled'] == true)) ...[
                    Text(t('Operational incident activity', 'نشاط الحوادث التشغيلية')),
                    Text(t(
                      'Optional separate consent for generic incident activity emails. No incident details are emailed. Renew consent after local alert preference changes. Only new activity is included.',
                      'موافقة مستقلة اختيارية لرسائل نشاط الحوادث العامة. لا تُرسل تفاصيل الحوادث. جدّد الموافقة بعد تغيير إعداد التنبيهات المحلية. يُدرج النشاط الجديد فقط.',
                    )),
                    Text(p['incident_consent_current'] == true
                        ? t('Incident email scope is current.', 'موافقة بريد الحوادث سارية.')
                        : t('No current incident email consent.', 'لا توجد موافقة سارية لبريد الحوادث.')),
                    if (p['incident_enabled'] == true)
                      OutlinedButton(
                        onPressed: busy ? null : () => save(true, incidentEnabled: false, rendered: rendered),
                        child: Text(t('Disable incident email scope', 'تعطيل نطاق بريد الحوادث')),
                      ),
                    if (p['incident_available'] == true &&
                        p['incident_consent_current'] != true) ...[
                      CheckboxListTile(
                        value: incidentConsent,
                        onChanged: busy ? null : (value) {
                          if (current(rendered)) {
                            setState(() => incidentConsent = value == true);
                          }
                        },
                        title: Text(t('I separately consent to generic incident activity emails.', 'أوافق بشكل مستقل على رسائل نشاط الحوادث العامة.')),
                      ),
                      FilledButton(
                        onPressed: busy || !incidentConsent ? null : () => save(true, incidentEnabled: true, rendered: rendered),
                        child: Text(t('Enable incident email scope', 'تفعيل نطاق بريد الحوادث')),
                      ),
                    ],
                  ],
                ],
                Text(
                  t(
                    'Handoff history — delivery unconfirmed',
                    'سجل النقل — التسليم غير مؤكد',
                  ),
                ),
                if (history != null &&
                    (history!['data'] as List).isEmpty)
                  Text(
                    t(
                      'No email notice handoffs on this page.',
                      'لا توجد عمليات نقل إشعارات بالبريد في هذه الصفحة.',
                    ),
                  ),
                for (final row
                    in (history?['data'] as List? ?? const []).whereType<Map>())
                  ListTile(
                    title: Text(stateLabel(row['state'])),
                    subtitle: Text(
                      '${serverEventTime(context, row['created_at'])} · ${row['evidence'] ?? ''}',
                    ),
                  ),
                if (page > 1)
                  TextButton(
                    onPressed: busy ? null : () => load(number: page - 1),
                    child: Text(t('Previous', 'السابق')),
                  ),
                if (history != null &&
                    (history!['current_page'] as int) <
                        (history!['last_page'] as int))
                  TextButton(
                    onPressed: busy ? null : () => load(number: page + 1),
                    child: Text(t('Next', 'التالي')),
                  ),
              ],
            ),
    );
  }
}
