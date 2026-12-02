import 'package:flutter/material.dart';
import 'api.dart';

String partnerCredentialsTitle(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'ar'
    ? 'بيانات اعتماد الشريك'
    : 'Partner credentials';

class OcpiCredentialsView extends StatefulWidget {
  final EvApi api;
  final int providerId;
  final VoidCallback onExpired;
  const OcpiCredentialsView({
    super.key,
    required this.api,
    required this.providerId,
    required this.onExpired,
  });
  @override
  State<OcpiCredentialsView> createState() => _OcpiCredentialsState();
}

class _OcpiCredentialsState extends State<OcpiCredentialsView>
    with WidgetsBindingObserver {
  Map<String, dynamic>? status;
  ApiPage<Map<String, dynamic>>? operations;
  String? message;
  bool busy = false, uncertain = false;
  int generation = 0;
  bool foreground = true;
  late bool Function() authorized;
  bool current(int epoch) =>
      mounted && foreground && authorized() && epoch == generation;
  String tr(String en, String ar) =>
      Localizations.localeOf(context).languageCode == 'ar' ? ar : en;
  String get path => 'ocpi/providers/${widget.providerId}/credentials';
  @override
  void initState() {
    super.initState();
    authorized = widget.api.sessionFence();
    WidgetsBinding.instance.addObserver(this);
    load();
  }

  void clearPrivate() {
    generation++;
    status = null;
    operations = null;
    message = null;
    busy = false;
    uncertain = false;
  }

  @override
  void didUpdateWidget(covariant OcpiCredentialsView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.api != widget.api ||
        oldWidget.providerId != widget.providerId) {
      clearPrivate();
      authorized = widget.api.sessionFence();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    foreground = state == AppLifecycleState.resumed;
    if (mounted)
      setState(() {
        if (!foreground) clearPrivate();
      });
  }

  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  Future<void> load({int page = 1}) async {
    if (!foreground || !authorized()) return;
    final epoch = ++generation;
    setState(() {
      busy = true;
      status = null;
      operations = null;
      message = null;
    });
    try {
      final value = Map<String, dynamic>.from(
        await widget.api.request(path, query: {'page': '$page'}),
      );
      final history = ApiPage<Map<String, dynamic>>.fromJson(
        value['operations'],
        (j) => j,
      );
      if (value['charging_commands_enabled'] != false ||
          value['billing_eligible'] != false)
        throw const FormatException('Unexpected partner authority');
      final matrix = value['capability_matrix'];
      if (matrix != null) {
        if (matrix is! Map ||
            matrix['evidence'] != 'NEGOTIATED_AND_CONFIGURED_SOFTWARE_ONLY' ||
            matrix['live_roaming_verified'] != false ||
            matrix['physical_availability_verified'] != false ||
            matrix['partner_conformance_verified'] != false ||
            matrix['payment_authority'] != false ||
            matrix['credentials_current'] is! bool ||
            !(matrix['peer_role'] == null ||
                ['CPO', 'EMSP'].contains(matrix['peer_role'])) ||
            matrix['modules'] is! List ||
            (matrix['modules'] as List).length != 4) {
          throw const FormatException('Invalid partner capability evidence');
        }
        if (matrix.containsKey('sandbox_command_policy_ready') ||
            matrix.containsKey('sandbox_reservation_policy_ready')) {
          final commands = matrix['sandbox_command_policy_ready'];
          final reservations = matrix['sandbox_reservation_policy_ready'];
          if (commands is! bool ||
              reservations is! bool ||
              (commands &&
                  (matrix['credentials_current'] != true ||
                      matrix['peer_role'] != 'CPO')) ||
              (reservations && !commands)) {
            throw const FormatException('Invalid sandbox policy evidence');
          }
        }
        final extended = [
          'contract_review_required', 'contract_review_permits_new_work',
          'local_role', 'local_token_sender_configured',
          'local_token_sender_credential_ready',
          'partner_token_receiver_negotiated',
          'partner_command_receiver_negotiated',
          'local_token_sender_request_ready',
        ].any(matrix.containsKey);
        if (extended && ([
          'contract_review_required', 'contract_review_permits_new_work',
          'local_token_sender_configured', 'local_token_sender_credential_ready',
          'partner_token_receiver_negotiated', 'partner_command_receiver_negotiated',
        ].any((key) => matrix[key] is! bool) ||
            !matrix.containsKey('local_role') ||
            !(matrix['local_role'] == null || ['CPO', 'EMSP'].contains(matrix['local_role'])) ||
            (matrix['contract_review_required'] == false && matrix['contract_review_permits_new_work'] != true) ||
            (matrix['local_token_sender_configured'] == true &&
                (matrix['local_role'] != 'EMSP' || matrix['peer_role'] != 'CPO')) ||
            (matrix['local_token_sender_credential_ready'] == true &&
                (matrix['local_token_sender_configured'] != true || matrix['credentials_current'] != true)) ||
            (matrix.containsKey('local_token_sender_request_ready') &&
                (matrix['local_token_sender_request_ready'] is! bool ||
                    (matrix['local_token_sender_request_ready'] == true &&
                        (matrix['local_token_sender_credential_ready'] != true ||
                            matrix['partner_token_receiver_negotiated'] != true ||
                            matrix['partner_command_receiver_negotiated'] != true)))) ||
            ((matrix['partner_token_receiver_negotiated'] == true ||
                matrix['partner_command_receiver_negotiated'] == true) && matrix['credentials_current'] != true) ||
            (matrix['contract_review_permits_new_work'] == false && matrix['sandbox_command_policy_ready'] == true))) {
          throw const FormatException('Invalid extended capability evidence');
        }
        final seen = <String>{};
        for (final item in matrix['modules'] as List) {
          if (item is! Map ||
              !['locations', 'tariffs', 'sessions', 'cdrs']
                  .contains(item['module']) ||
              !seen.add(item['module'] as String) ||
              [
                'partner_sender_negotiated',
                'local_receiver_configured',
                'local_receiver_active',
                'local_sender_configured',
                'local_sender_active',
                'sandbox_delivery_software_enabled',
              ].any((key) => item[key] is! bool) ||
              (item['local_receiver_active'] == true &&
                  item['local_receiver_configured'] != true) ||
              (item.containsKey('local_receiver_request_ready') &&
                  (item['local_receiver_request_ready'] is! bool ||
                      (item['local_receiver_request_ready'] == true &&
                          item['local_receiver_active'] != true))) ||
              (item['local_sender_active'] == true &&
                  (item['local_sender_configured'] != true ||
                      matrix['credentials_current'] != true)) ||
              (item.containsKey('partner_receiver_negotiated') &&
                  (item['partner_receiver_negotiated'] is! bool ||
                      (item['partner_receiver_negotiated'] == true &&
                          (item['local_sender_configured'] != true ||
                              matrix['credentials_current'] != true)) ||
                      (item['sandbox_delivery_software_enabled'] == true &&
                          item['partner_receiver_negotiated'] != true))) ||
              (item['sandbox_delivery_software_enabled'] == true &&
                  item['local_sender_active'] != true) ||
              (extended && matrix['contract_review_permits_new_work'] == false &&
                  !['sessions', 'cdrs'].contains(item['module']) &&
                  (item['local_receiver_request_ready'] == true ||
                      item['local_sender_active'] == true)) ||
              (extended && (item['partner_read_request_ready'] is! bool ||
                  (item['partner_read_request_ready'] == true &&
                      (item['partner_sender_negotiated'] != true ||
                          (matrix['contract_review_permits_new_work'] == false &&
                              !['sessions', 'cdrs'].contains(item['module'])))) ||
                  (matrix['contract_review_permits_new_work'] == false &&
                      item['sandbox_delivery_software_enabled'] == true)))) {
            throw const FormatException('Invalid module capability evidence');
          }
        }
      }
      if (current(epoch))
        setState(() {
          status = value;
          operations = history;
          uncertain = false;
        });
    } catch (e) {
      fail(e, epoch);
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  void fail(Object e, int epoch) {
    if (!current(epoch)) return;
    setState(() {
      status = null;
      operations = null;
      message = uncertain
          ? tr(
              'Outcome uncertain. No automatic retry. Refresh the recorded operation before further action.',
              'النتيجة غير مؤكدة. لن تتكرر العملية تلقائيًا. حدّث سجل العملية قبل أي إجراء آخر.',
            )
          : tr(
              'Partner credentials unavailable.',
              'بيانات اعتماد الشريك غير متاحة.',
            );
    });
    if (e is ApiException && [401, 419].contains(e.status)) widget.onExpired();
  }

  Future<void> exchange(String action) async {
    if (!foreground || !authorized() || busy || uncertain) return;
    final decision = generation;
    final reason = await showDialog<String>(
      context: context,
      builder: (_) => _ApprovalNote(
        title: actionTitle(action),
        ar: Localizations.localeOf(context).languageCode == 'ar',
        authorized: () => current(decision),
      ),
    );
    if (!current(decision) || reason == null || busy || uncertain) return;
    final body = {
      'action': action,
      'reason': reason,
      'idempotency_key': operationKey(),
    };
    final epoch = ++generation;
    setState(() {
      busy = true;
      message = null;
    });
    try {
      await widget.api.request(path, method: 'POST', body: body);
      if (current(epoch)) await load();
    } catch (e) {
      if (current(epoch)) {
        setState(() => uncertain = true);
        fail(e, epoch);
      }
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  String stateTitle(String state) => switch (state) {
    'awaiting_registration' || 'awaiting_peer' => tr(
      'Awaiting approved partner enrollment',
      'في انتظار تسجيل الشريك المعتمد',
    ),
    'enrollment_expired' => tr(
      'Enrollment window expired',
      'انتهت مهلة التسجيل',
    ),
    'superseded' => tr('Enrollment replaced', 'تم استبدال التسجيل'),
    'active' => tr('Credentials active', 'بيانات الاعتماد نشطة'),
    'not_exchanged' => tr(
      'Credentials not exchanged',
      'لم يتم تبادل بيانات الاعتماد',
    ),
    'dispatching' => tr(
      'Exchange awaiting acknowledgement',
      'تبادل البيانات في انتظار التأكيد',
    ),
    'acknowledged' => tr('Exchange acknowledged', 'تم تأكيد التبادل'),
    'outcome_unknown' => tr(
      'Exchange outcome uncertain',
      'نتيجة التبادل غير مؤكدة',
    ),
    'revoked' => tr('Credentials revoked', 'تم إلغاء بيانات الاعتماد'),
    'unregistered' => tr(
      'Credentials unregistered',
      'تم إلغاء تسجيل بيانات الاعتماد',
    ),
    'configuration_changed' || 'ownership_changed' => tr(
      'Configuration or ownership requires review',
      'تتطلب التهيئة أو الملكية مراجعة',
    ),
    _ => tr('Credentials require review', 'تتطلب بيانات الاعتماد مراجعة'),
  };

  String actionTitle(String action) => switch (action) {
    'prepare_incoming' => tr(
      'Prepare incoming enrollment',
      'تهيئة تسجيل الشريك الوارد',
    ),
    'peer_register' => tr('Peer enrolled', 'تم تسجيل الشريك'),
    'register' => tr(
      'Exchange partner credentials',
      'تبادل بيانات اعتماد الشريك',
    ),
    'rotate' => tr('Rotate partner credentials', 'تدوير بيانات اعتماد الشريك'),
    'unregister' => tr(
      'Unregister partner credentials',
      'إلغاء تسجيل بيانات اعتماد الشريك',
    ),
    'peer_rotate' => tr(
      'Peer rotated credentials',
      'قام الشريك بتدوير بيانات الاعتماد',
    ),
    'peer_revoke' => tr(
      'Peer revoked credentials',
      'قام الشريك بإلغاء بيانات الاعتماد',
    ),
    _ => tr('Credential operation', 'عملية بيانات الاعتماد'),
  };

  @override
  Widget build(BuildContext context) {
    if (!foreground || !authorized())
      return Scaffold(
        appBar: AppBar(title: Text(partnerCredentialsTitle(context))),
      );
    return Scaffold(
      appBar: AppBar(title: Text(partnerCredentialsTitle(context))),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(
            tr(
              'Tokens stay on the server. Exchanges are one-shot. Unknown outcomes require partner reconciliation. No charging or billing authority is granted.',
              'تبقى الرموز على الخادم. يُنفذ التبادل مرة واحدة. تتطلب النتائج غير المعروفة مطابقة مع الشريك. لا تُمنح صلاحية الشحن أو الفوترة.',
            ),
          ),
          TextButton(
            onPressed: busy ? null : () => load(page: operations?.current ?? 1),
            child: Text(tr('Refresh', 'تحديث')),
          ),
          if (busy) const LinearProgressIndicator(),
          if (message != null) Text(message!),
          if (status != null) ...[
            Text(stateTitle('${status!['state']}')),
            for (final entry in [
              [
                'configured_receiver_modules',
                tr('Configured partner reception', 'استقبال الشريك المهيأ'),
              ],
              [
                'active_receiver_modules',
                tr('Active credential reception', 'استقبال التفويض النشط'),
              ],
            ])
              if (status![entry[0]] is List)
                Text(
                  '${entry[1]}: ${(status![entry[0]] as List).where((m) => ['locations', 'tariffs', 'sessions', 'cdrs'].contains(m)).join(', ')}',
                ),

            if (status!['configured'] != true)
              Text(
                tr(
                  'Approved managed credentials configuration unavailable.',
                  'تهيئة بيانات الاعتماد المُدارة المعتمدة غير متاحة.',
                ),
              ),
            if (status!['bootstrap_expires_at'] != null)
              Text(
                '${tr('Enrollment expires (UTC)', 'تنتهي مهلة التسجيل (UTC)')}: ${status!['bootstrap_expires_at']}',
              ),
            if (status!['exchanged_at'] != null)
              Text('${status!['exchanged_at']}'),
            for (final action in (status!['available_actions'] as List? ?? []))
              if ([
                'register',
                'rotate',
                'unregister',
                'prepare_incoming',
              ].contains(action))
                TextButton(
                  onPressed: busy || uncertain
                      ? null
                      : () => exchange(action as String),
                  child: Text(actionTitle(action as String)),
                ),

            if (status!['capability_matrix'] is Map) ...[
              Text(tr(
                'Configured/negotiated source modules only. No live roaming, charging or payment approval.',
                'وحدات المصدر المهيأة أو المتفاوض عليها فقط، دون موافقة على التجوال أو الشحن أو الدفع الفعلي.',
              )),
              if (status!['capability_matrix']['sandbox_command_policy_ready']
                  is bool)
                Text(
                  '${tr('Sandbox command policy', 'سياسة أوامر الاختبار')}: ${status!['capability_matrix']['sandbox_command_policy_ready'] == true ? tr('yes', 'نعم') : tr('no', 'لا')} · '
                  '${tr('Sandbox reservation policy', 'سياسة الحجز التجريبي')}: ${status!['capability_matrix']['sandbox_reservation_policy_ready'] == true ? tr('yes', 'نعم') : tr('no', 'لا')}',
                ),
              if (status!['capability_matrix']['contract_review_permits_new_work'] is bool) ...[
                Text(
                  tr('Local role: ', 'الدور المحلي: ') +
                      (status!['capability_matrix']['local_role'] ?? '—').toString(),
                ),
                Text(tr('Contract review permits new work: ', 'مراجعة العقد للعمل الجديد: ') +
                    (status!['capability_matrix']['contract_review_permits_new_work'] == true ? tr('yes', 'نعم') : tr('no', 'لا'))),
                for (final entry in [
                  ['local_token_sender_configured', tr('Sandbox token sender configured', 'مرسل رموز الاختبار مهيأ')],
                  ['local_token_sender_credential_ready', tr('Token sender credential readiness', 'جاهزية بيانات اعتماد مرسل الرموز')],
                  ['partner_token_receiver_negotiated', tr('Peer token receiver negotiated', 'مستقبل الرموز المتفاوض عليه')],
                  ['partner_command_receiver_negotiated', tr('Peer command receiver negotiated', 'مستقبل الأوامر المتفاوض عليه')],
                ])
                  Text(entry[1] + ': ' + (status!['capability_matrix'][entry[0]] == true ? tr('yes', 'نعم') : tr('no', 'لا'))),
              ],
              if (status!['capability_matrix']['local_token_sender_request_ready'] is bool)
                Text(tr('Sandbox token protocol readiness: ', 'جاهزية بروتوكول الرموز التجريبي: ') +
                    (status!['capability_matrix']['local_token_sender_request_ready'] == true ? tr('yes', 'نعم') : tr('no', 'لا'))),
              for (final row in status!['capability_matrix']['modules'] as List)
                Text(
                  '${row['module']}: ${tr('Partner read', 'قراءة الشريك')} ${row['partner_sender_negotiated'] == true ? tr('yes', 'نعم') : tr('no', 'لا')} · '
                  '${row['partner_read_request_ready'] is bool ? tr('Read request ready', 'جاهزية طلب القراءة') + ' ' + (row['partner_read_request_ready'] == true ? tr('yes', 'نعم') : tr('no', 'لا')) + ' · ' : ''}'
                  '${tr('Local receive', 'استقبال محلي')} ${row['local_receiver_active'] == true ? tr('yes', 'نعم') : tr('no', 'لا')} · '
                  '${row['local_receiver_request_ready'] is bool ? tr('Receive requests ready', 'جاهزية طلب الاستقبال') + ' ' + (row['local_receiver_request_ready'] == true ? tr('yes', 'نعم') : tr('no', 'لا')) + ' · ' : ''}'
                  '${tr('Local sender configured', 'مرسل محلي مهيأ')} ${row['local_sender_configured'] == true ? tr('yes', 'نعم') : tr('no', 'لا')} · '
                  '${tr('Local send', 'إرسال محلي')} ${row['local_sender_active'] == true ? tr('yes', 'نعم') : tr('no', 'لا')} · '
                  '${row['partner_receiver_negotiated'] is bool ? tr('Peer receiver negotiated', 'مستقبل الشريك المتفاوض عليه') + ' ' + (row['partner_receiver_negotiated'] == true ? tr('yes', 'نعم') : tr('no', 'لا')) + ' · ' : ''}'
                  '${tr('Sandbox delivery', 'إرسال تجريبي')} ${row['sandbox_delivery_software_enabled'] == true ? tr('yes', 'نعم') : tr('no', 'لا')}',
                ),
            ],

          ],
          if (operations != null) ...[
            for (final op in operations!.items)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        '#${op['id']} · ${actionTitle('${op['action']}')} · ${stateTitle('${op['state']}')}',
                      ),
                      Text('${op['attempted_at'] ?? op['created_at']}'),
                    ],
                  ),
                ),
              ),
            Row(
              children: [
                TextButton(
                  onPressed: busy || operations!.current <= 1
                      ? null
                      : () => load(page: operations!.current - 1),
                  child: Text(tr('Previous', 'السابق')),
                ),
                Text('${operations!.current} / ${operations!.last}'),
                TextButton(
                  onPressed: busy || operations!.current >= operations!.last
                      ? null
                      : () => load(page: operations!.current + 1),
                  child: Text(tr('Next', 'التالي')),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }
}

class _ApprovalNote extends StatefulWidget {
  final String title;
  final bool ar;
  final bool Function() authorized;
  const _ApprovalNote({
    required this.title,
    required this.ar,
    required this.authorized,
  });
  @override
  State<_ApprovalNote> createState() => _ApprovalNoteState();
}

class _ApprovalNoteState extends State<_ApprovalNote>
    with WidgetsBindingObserver {
  final note = TextEditingController();
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed && mounted) {
      FocusScope.of(context).unfocus();
      setState(note.clear);
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: Text(widget.title),
    content: TextField(
      controller: note,
      maxLength: 2000,
      onChanged: (_) => setState(() {}),
      decoration: InputDecoration(
        labelText: widget.ar
            ? 'ملاحظة اعتماد المشغّل'
            : 'Operator approval note',
      ),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: Text(widget.ar ? 'إلغاء' : 'Cancel'),
      ),
      TextButton(
        onPressed: !widget.authorized() || note.text.trim().length < 10
            ? null
            : () => Navigator.pop(context, note.text.trim()),
        child: Text(widget.ar ? 'تأكيد' : 'Confirm'),
      ),
    ],
  );
}
