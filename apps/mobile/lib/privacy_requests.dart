import 'privacy_copy.dart';
import 'dart:math';
import 'package:flutter/material.dart';
import 'api.dart';

/// Authenticated data subject requests only; account deletion is never performed here.
class PrivacyRequestsView extends StatefulWidget {
  final EvApi api;
  final int ownerId;
  final VoidCallback onExpired;
  const PrivacyRequestsView({
    super.key,
    required this.api,
    required this.ownerId,
    required this.onExpired,
  });

  @override
  State<PrivacyRequestsView> createState() => _PrivacyRequestsState();
}

class _PrivacyRequestsState extends State<PrivacyRequestsView>
    with WidgetsBindingObserver {
  final reason = TextEditingController();
  final contactPassword = TextEditingController();
  final contactFactor = TextEditingController();
  int? contactCase;
  bool contactConfirmed = false;

  void clearContact() {
    contactPassword.clear();
    contactFactor.clear();
    contactCase = null;
    contactConfirmed = false;
  }
  final securityPassword = TextEditingController();
  final securityFactor = TextEditingController();
  int? securityCase;
  bool securityConfirmed = false;

  void clearSecurity() {
    securityPassword.clear();
    securityFactor.clear();
    securityCase = null;
    securityConfirmed = false;
  }
  final items = <Map<String, dynamic>>[];
  String kind = 'access';
  String? error, success, pendingId;
  Map<String, dynamic>? pendingBody;
  bool confirmed = false,
      loading = false,
      sending = false,
      background = false,
      historyLoaded = false;
  int generation = 0, page = 1, lastPage = 1;
  late bool Function() accountFence;

  bool get arabic => Localizations.localeOf(context).languageCode == 'ar';
  String t(String en, String ar) => arabic ? ar : en;
  String status(String value) => switch (value) {
    'pending' => t('Submitted', 'تم التقديم'),
    'reviewing' => t('Under review', 'قيد المراجعة'),
    'closed_review' => t('Review closed', 'أُغلقت المراجعة'),
    'blocked_external' => t('External review required', 'مراجعة خارجية مطلوبة'),
    'withdrawn' => t('Withdrawn', 'تم السحب'),
    _ => value,
  };

  String outcome(String value) => switch (value) {
    'referred' => t('Referred to compliance', 'أُحيل للامتثال'),
    'declined' => t('Declined after review', 'رُفض بعد المراجعة'),
    'review_documented' => t('Review documented', 'المراجعة موثقة'),
    _ => value,
  };

  @override
  void initState() {
    super.initState();
    accountFence = widget.api.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    // First mount may occur while the OS has already hidden the app. Never
    // fetch private data-subject requests in that state or on silent resume.
    background = lifecycle != null && lifecycle != AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    if (!background) refresh();
  }

  @override
  void didUpdateWidget(covariant PrivacyRequestsView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (identical(oldWidget.api, widget.api) &&
        oldWidget.ownerId == widget.ownerId &&
        accountFence()) return;
    // A reused view must not expose another account's private reasons or
    // hold an operation key from a prior authentication context.
    clearPrivate();
    accountFence = widget.api.sessionFence();
    if (!background) refresh();
  }

  void clearPrivate() {
    generation++;
    clearSecurity();
    clearContact();
    reason.clear();
    items.clear();
    kind = 'access';
    confirmed = loading = sending = false;
    pendingId = null;
    pendingBody = null;
    error = success = null;
    page = lastPage = 1;
    historyLoaded = false;
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (!mounted) return;
    setState(() {
      background = state != AppLifecycleState.resumed;
      clearPrivate();
    });
  }

  bool rejectStale() {
    if (!background && accountFence()) return false;
    if (mounted) setState(clearPrivate);
    return true;
  }

  void finish(int ticket, bool Function() fence, {bool writing = false}) {
    if (!mounted || ticket != generation) return;
    setState(() {
      if (!fence()) {
        clearPrivate();
      } else if (writing) {
        sending = false;
      } else {
        loading = false;
      }
    });
  }

  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    reason.dispose();
    contactPassword.dispose();
    contactFactor.dispose();
    securityPassword.dispose();
    securityFactor.dispose();
    super.dispose();
  }

  void handleFailure(Object error, int ticket, bool Function() fence) {
    if (!mounted || ticket != generation || background) return;
    // Only a still-current EvApi expiration may outlive the request fence.
    if (error is ApiException && error.endsCurrentSession) {
      setState(clearPrivate);
      widget.onExpired();
      return;
    }
    if (fence()) failure(error);
  }

  void failure(Object e) {
    if (e is ApiException && [401, 419].contains(e.status)) widget.onExpired();
    if (mounted)
      setState(() {
        // No historical withdraw/export control remains usable after an
        // unverified GET, POST receipt, or mutation outcome.
        clearSecurity();
        clearContact();
        items.clear();
        historyLoaded = false;
        error = e is ApiException && e.status == 409
            ? t(
                'Request changed or key conflicts. Refresh before retrying.',
                'تغير الطلب أو تعارض المعرف. حدّث قبل إعادة المحاولة.',
              )
            : t(
                'Unable to verify the result. Refresh your private request history before trying again.',
                'تعذّر التحقق من النتيجة. حدّث سجل طلباتك الخاصة قبل المحاولة مجدداً.',
              );
      });
  }

  ApiPage<Map<String, dynamic>> verifiedHistory(dynamic response, int requested) {
    final data = ApiPage<Map<String, dynamic>>.fromJson(response, (v) => v);
    if (requested < 1 ||
        requested > 100000 ||
        data.current != requested ||
        data.last < requested ||
        data.last > 100000 ||
        data.total < 0 ||
        data.items.length > 25 ||
        data.total < (requested - 1) * 25 + data.items.length ||
        data.last != (data.total == 0 ? 1 : (data.total - 1) ~/ 25 + 1)) {
      throw const FormatException('Unverified private request page');
    }
    final seen = <int>{};
    for (final row in data.items) {
      if (row['id'] is! int ||
          (row['id'] as int) <= 0 ||
          !seen.add(row['id'] as int) ||
          (row['created_at'] != null &&
              (row['created_at'] is! String ||
                  (row['created_at'] as String).length > 80)) ||
          !const {'access', 'correction', 'erasure'}.contains(row['kind']) ||
          !const {
            'pending', 'reviewing', 'closed_review', 'blocked_external', 'withdrawn',
          }.contains(row['status']) ||
          (row['details'] != null &&
              (row['details'] is! String ||
                  (row['details'] as String).length > 2000)) ||
          (row['copy'] != null &&
              (row['copy'] is! Map ||
                  !const {'available', 'expired', 'revoked'}
                      .contains((row['copy'] as Map)['status']) ||
                  ((row['copy'] as Map)['status'] == 'available' &&
                      ((row['copy'] as Map)['expires_at'] is! String ||
                          (((row['copy'] as Map)['expires_at']) as String)
                              .length > 80))))) {
        throw const FormatException('Unverified private request record');
      }
    }
    return data;
  }

  Future<void> refresh([int target = 1]) async {
    if (rejectStale()) return;
    final ticket = ++generation, fence = widget.api.sessionFence();
    setState(() {
      clearSecurity();
      clearContact();
      loading = true;
      error = null;
      items.clear();
      historyLoaded = false;
    });
    try {
      final result = await widget.api.request(
        'account/privacy-requests',
        query: {'page': target.toString()},
      );
      final data = verifiedHistory(result, target);
      if (!mounted || ticket != generation || !fence()) return;
      setState(() {
        historyLoaded = true;
        page = data.current;
        lastPage = data.last;
        items
          ..clear()
          ..addAll(data.items);
      });
    } catch (e) {
      handleFailure(e, ticket, fence);
    } finally {
      finish(ticket, fence);
    }
  }

  Future<void> openCopy(int id) async {
    if (rejectStale() || sending || loading) return;
    final ticket = generation, historyPage = page;
    final api = widget.api, onExpired = widget.onExpired;
    final ownerId = widget.ownerId;
    final session = accountFence;
    Future<void>? discard;
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) {
          if (!session()) return Scaffold(appBar: AppBar());
          return PrivacyCopyPage(
            api: api,
            requestId: id,
            ownerId: ownerId,
            onExpired: onExpired,
            onDiscardStarted: (finished) {
              discard = finished;
            },
          );
        },
      ),
    );
    final pendingDiscard = discard;
    if (pendingDiscard == null ||
        !mounted ||
        ticket != generation ||
        rejectStale()) {
      return;
    }
    // Reopening a copy must use history read after the discard has settled.
    setState(() {
      items.clear();
      historyLoaded = false;
      loading = true;
    });
    await pendingDiscard;
    if (!mounted || ticket != generation || rejectStale()) return;
    await refresh(historyPage);
  }

  String createIdentity() {
    final rng = Random.secure();
    return List.generate(
      4,
      (_) => rng.nextInt(1 << 32).toRadixString(16).padLeft(8, '0'),
    ).join();
  }

  void newRequest() {
    setState(() {
      pendingId = null;
      pendingBody = null;
      kind = 'access';
      reason.clear();
      confirmed = false;
      error = success = null;
    });
  }

  Future<void> submit() async {
    if (rejectStale()) return;
    if (sending || loading || !confirmed) {
      if (!confirmed)
        setState(
          () => error = t(
            'Confirm the review notice first.',
            'أكد فهمك لبيان المراجعة أولاً.',
          ),
        );
      return;
    }
    final explanation = reason.text.trim();
    if (explanation.isNotEmpty && explanation.length < 10) {
      setState(
        () => error = t(
          'Use at least 10 characters for extra details.',
          'اكتب ١٠ أحرف على الأقل للتوضيح الإضافي.',
        ),
      );
      return;
    }
    // This is the explicit right selected and confirmed by the account holder,
    // not a claim that data was exported, corrected or erased.
    final defaults = {
      'access': 'I request access to my personal account data.',
      'correction':
          'I request a review of corrections to my personal account data.',
      'erasure': 'I request a review of deletion of my personal account data.',
    };
    final body = <String, dynamic>{
      'kind': kind,
      'details': explanation.isEmpty ? defaults[kind]! : explanation,
    };
    if (pendingBody != null &&
        (pendingBody!['kind'] != body['kind'] ||
            pendingBody!['details'] != body['details'])) {
      setState(
        () => error = t(
          'Retry the same request or start a different request.',
          'أعد إرسال الطلب نفسه أو ابدأ طلباً مختلفاً.',
        ),
      );
      return;
    }
    pendingId ??= createIdentity();
    pendingBody ??= body;
    final ticket = generation, fence = widget.api.sessionFence();
    setState(() {
      clearSecurity();
      clearContact();
      sending = true;
      error = success = null;
      items.clear();
      historyLoaded = false;
    });
    try {
      final posted = await widget.api.request(
        'account/privacy-requests',
        method: 'POST',
        body: {...pendingBody!, 'idempotency_key': pendingId},
      );
      if (!mounted || ticket != generation || !fence()) return;
      // A successful POST followed by a failed GET has an uncertain UI
      // outcome. Keep the SAME idempotency key until the submitted request
      // is visible in the authenticated list, so retry cannot duplicate it.
      final response = await widget.api.request(
        'account/privacy-requests',
        query: {'page': '1'},
      );
      if (!mounted || ticket != generation || !fence()) return;
      final data = verifiedHistory(response, 1);
      final savedId = (posted as Map)['id'];
      if (savedId == null || !data.items.any((item) => item['id'] == savedId)) {
        throw const FormatException(
          'Submitted privacy request not yet visible in history',
        );
      }
      setState(() {
        historyLoaded = true;
        page = data.current;
        lastPage = data.last;
        items
          ..clear()
          ..addAll(data.items);
        pendingId = null;
        pendingBody = null;
        kind = 'access';
        reason.clear();
        confirmed = false;
        success = t('Request recorded for review.', 'تم تسجيل الطلب للمراجعة.');
      });
    } catch (e) {
      handleFailure(e, ticket, fence);
    } finally {
      finish(ticket, fence, writing: true);
    }
  }

  Future<void> withdraw(int id) async {
    if (rejectStale()) return;
    if (sending || loading) return;
    final ticket = generation, fence = widget.api.sessionFence();
    setState(() {
      clearSecurity();
      clearContact();
      sending = true;
      error = success = null;
      items.clear();
      historyLoaded = false;
    });
    try {
      await widget.api.request(
        'account/privacy-requests/' + id.toString() + '/withdraw',
        method: 'POST',
        body: {},
      );
      if (!mounted || ticket != generation || !fence()) return;
      setState(() => sending = false);
      await refresh(page);
    } catch (e) {
      handleFailure(e, ticket, fence);
    } finally {
      finish(ticket, fence, writing: true);
    }
  }

  Future<void> secureErasure(int id) async {
    if (rejectStale() || sending || loading || securityCase != id ||
        !securityConfirmed || securityPassword.text.isEmpty ||
        !items.any((row) => row['id'] == id && row['kind'] == 'erasure' &&
            const {'pending', 'reviewing', 'blocked_external'}.contains(row['status']))) {
      return;
    }
    final currentApi = widget.api;
    final onExpired = widget.onExpired;
    final fence = currentApi.sessionFence();
    final payload = <String, dynamic>{
      'confirmation': 'discard_copies_and_revoke_sessions',
      'password': securityPassword.text,
      'second_factor_code': securityFactor.text,
    };
    final ticket = ++generation;
    setState(() {
      clearSecurity();
      clearContact();
      sending = true;
      error = success = null;
      items.clear();
      historyLoaded = false;
    });
    try {
      final receipt = await currentApi.request(
        'account/privacy-requests/$id/secure-account',
        method: 'POST',
        body: payload,
      );
      // A confirmed revocation must clear the old device credential even
      // if the view was hidden or closed during the write. Never clear a
      // newer account: the captured API session fence owns this cleanup.
      if (!fence()) return;
      if (receipt is! Map ||
          receipt['request_id'] != id ||
          !const {'pending', 'reviewing', 'blocked_external'}.contains(receipt['case_status']) ||
          receipt['derived_copies_discarded'] is! int ||
          (receipt['derived_copies_discarded'] as int) < 0 ||
          (receipt['derived_copies_discarded'] as int) > 250 ||
          receipt['sessions_revoked'] != true ||
          receipt['sign_in_required'] != true ||
          receipt['source_records_deleted'] != false ||
          receipt['automated_erasure_performed'] != false ||
          receipt['manual_processing_required'] != true) {
        throw const FormatException('Unverified erasure security receipt');
      }
      if (mounted && identical(widget.api, currentApi)) setState(clearPrivate);
      await currentApi.forgetRevokedSession(onCleared: onExpired);
    } catch (e) {
      handleFailure(e, ticket, fence);
    } finally {
      payload.clear();
      finish(ticket, fence, writing: true);
    }
  }

  Future<void> minimizeContact(int id) async {
    if (rejectStale() || sending || loading || contactCase != id ||
        !contactConfirmed || contactPassword.text.isEmpty ||
        !items.any((row) => row['id'] == id && row['kind'] == 'erasure' &&
            const {'pending', 'reviewing', 'blocked_external'}.contains(row['status']))) {
      return;
    }
    final payload = <String, dynamic>{
      'confirmation': 'remove_optional_phone',
      'password': contactPassword.text,
      'second_factor_code': contactFactor.text,
    };
    final ticket = ++generation, fence = widget.api.sessionFence();
    setState(() {
      clearContact();
      clearSecurity();
      sending = true;
      success = error = null;
      items.clear();
      historyLoaded = false;
    });
    try {
      final result = await widget.api.request(
        'account/privacy-requests/$id/minimize-contact',
        method: 'POST',
        body: payload,
      );
      if (!mounted || ticket != generation || !fence() || background) return;
      bool bounded(dynamic n) => n is int && n >= 0 && n <= 250;
      if (result is! Map ||
          result['request_id'] != id ||
          !const {'pending', 'reviewing', 'blocked_external'}.contains(result['case_status']) ||
          result['optional_phone_removed'] != true ||
          result['profile_phone_changed'] is! bool ||
          !bounded(result['live_challenges_cancelled']) ||
          !bounded(result['challenge_payloads_cleared']) ||
          result['verification_receipts_retained'] != true ||
          result['external_deletion_verified'] != false ||
          result['account_deleted'] != false ||
          result['automated_erasure_performed'] != false ||
          result['manual_processing_required'] != true) {
        throw const FormatException('Unverified optional contact receipt');
      }
      setState(() {
        success = t(
          'Optional phone removal recorded. External deletion is not verified; your erasure request remains under review.',
          'سُجلت إزالة الهاتف الاختياري؛ لم يُتحقق من الحذف الخارجي ولا يزال طلب الحذف قيد المراجعة.',
        );
      });
    } catch (e) {
      handleFailure(e, ticket, fence);
    } finally {
      payload.clear();
      finish(ticket, fence, writing: true);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(t('Privacy and data requests', 'طلبات الخصوصية والبيانات')),
    ),
    body: SafeArea(
      child: background || !accountFence()
          ? Center(
              child: Text(
                t(
                  'Private request details cleared. Return to your account to continue.',
                  'تم مسح تفاصيل الطلب الخاصة. ارجع إلى حسابك للمتابعة.',
                ),
              ),
            )
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(
                  t(
                    'You can request a copy of your personal data or a review of account deletion. Submitting a request does not delete your account, charging history, invoices or legally retained records.',
                    'يمكنك طلب نسخة من بياناتك الشخصية أو مراجعة حذف حسابك. تقديم الطلب لا يحذف الحساب أو سجل الشحن أو الفواتير أو السجلات المحتفظ بها قانونياً.',
                  ),
                ),
                if (loading) const LinearProgressIndicator(),
                if (error != null)
                  Semantics(
                    liveRegion: true,
                    child: Text(error!, key: const Key('privacy-error')),
                  ),
                if (success != null)
                  Semantics(
                    liveRegion: true,
                    child: Text(success!, key: const Key('privacy-success')),
                  ),
                const SizedBox(height: 12),
                DropdownButtonFormField<String>(
                  isExpanded: true,
                  key: ValueKey('privacy-kind-' + kind),
                  initialValue: kind,
                  decoration: InputDecoration(
                    labelText: t('Request type', 'نوع الطلب'),
                  ),
                  items: [
                    DropdownMenuItem(
                      value: 'access',
                      child: Text(
                        t('Personal data access', 'الوصول للبيانات الشخصية'),
                      ),
                    ),
                    DropdownMenuItem(
                      value: 'correction',
                      child: Text(
                        t('Personal data correction', 'تصحيح البيانات الشخصية'),
                      ),
                    ),
                    DropdownMenuItem(
                      value: 'erasure',
                      child: Text(
                        t('Account deletion review', 'مراجعة حذف الحساب'),
                      ),
                    ),
                  ],
                  onChanged: sending
                      ? null
                      : (v) => setState(() => kind = v ?? 'access'),
                ),
                TextFormField(
                  key: const Key('privacy-reason'),
                  controller: reason,
                  maxLength: 500,
                  minLines: 2,
                  maxLines: 4,
                  decoration: InputDecoration(
                    labelText: t(
                      'Optional extra details (10+ characters)',
                      'توضيح إضافي اختياري (١٠ أحرف على الأقل)',
                    ),
                  ),
                ),
                CheckboxListTile(
                  key: const Key('privacy-confirm'),
                  value: confirmed,
                  onChanged: sending
                      ? null
                      : (v) => setState(() => confirmed = v == true),
                  title: Text(
                    t(
                      'I understand this is a review request, not instant account deletion.',
                      'أفهم أن هذا طلب مراجعة وليس حذفاً فورياً للحساب.',
                    ),
                  ),
                ),
                FilledButton(
                  key: const Key('privacy-submit'),
                  onPressed: sending || loading ? null : submit,
                  child: Text(
                    t('Submit privacy request', 'إرسال طلب الخصوصية'),
                  ),
                ),
                TextButton(
                  onPressed: sending ? null : newRequest,
                  child: Text(t('Start different request', 'بدء طلب مختلف')),
                ),
                const Divider(),
                Row(
                  children: [
                    Expanded(
                      child: Text(
                        t('My requests', 'طلباتي'),
                        style: Theme.of(context).textTheme.titleLarge,
                      ),
                    ),
                    IconButton(
                      icon: const Icon(Icons.refresh),
                      tooltip: t('Refresh', 'تحديث'),
                      onPressed: sending || loading
                          ? null
                          : () => refresh(page),
                    ),
                  ],
                ),
                if (!loading && historyLoaded && items.isEmpty)
                  Text(
                    t('No privacy requests yet.', 'لا توجد طلبات خصوصية بعد.'),
                  ),
                if (!loading && !historyLoaded)
                  Text(
                    t(
                      'Refresh to load your private request history.',
                      'حدّث لتحميل سجل طلباتك الخاصة.',
                    ),
                  ),
                for (final row in items)
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            row['kind'] == 'erasure'
                                ? t(
                                    'Account deletion review',
                                    'مراجعة حذف الحساب',
                                  )
                                : row['kind'] == 'correction'
                                ? t(
                                    'Personal data correction',
                                    'تصحيح البيانات الشخصية',
                                  )
                                : t(
                                    'Personal data access',
                                    'الوصول للبيانات الشخصية',
                                  ),
                          ),
                          Text(status((row['status'] ?? '').toString())),
                          if (row['details'] is String)
                            Text(row['details'] as String),
                          if (row['copy'] is Map &&
                              row['copy']['status'] == 'available')
                            TextButton(
                              onPressed: sending || loading
                                  ? null
                                  : () => openCopy(row['id'] as int),
                              child: Text(
                                t(
                                  'View private account copy',
                                  'عرض نسخة الحساب الخاصة',
                                ),
                              ),
                            ),
                          if ([
                            'pending',
                            'reviewing',
                            'blocked_external',
                          ].contains(row['status']))
                            TextButton(
                              onPressed: sending || loading
                                  ? null
                                  : () => withdraw(row['id'] as int),
                              child: Text(t('Withdraw request', 'سحب الطلب')),
                            ),
                          if (row['kind'] == 'erasure' &&
                              const {'pending', 'reviewing', 'blocked_external'}.contains(row['status'])) ...[
                            TextButton(
                              key: ValueKey('privacy-contact-open-${row['id']}'),
                              onPressed: sending || loading ? null : () {
                                if (rejectStale()) return;
                                setState(() {
                                  clearContact();
                                  clearSecurity();
                                  contactCase = row['id'] as int;
                                });
                              },
                              child: Text(t('Remove optional phone data', 'إزالة بيانات الهاتف الاختيارية')),
                            ),
                            if (contactCase == row['id']) ...[
                              Text(t(
                                'Removes the optional phone and live verification payloads only. Historical receipts, private copies, external records and your account are retained.',
                                'يزيل الهاتف الاختياري وبيانات التحقق النشطة فقط؛ تبقى السجلات التاريخية والنسخ الخاصة والسجلات الخارجية والحساب.',
                              )),
                              TextField(
                                key: const Key('privacy-contact-password'),
                                controller: contactPassword,
                                obscureText: true,
                                autocorrect: false,
                                enableSuggestions: false,
                                maxLength: 128,
                                decoration: InputDecoration(labelText: t('Current password', 'كلمة المرور الحالية')),
                              ),
                              TextField(
                                key: const Key('privacy-contact-factor'),
                                controller: contactFactor,
                                obscureText: true,
                                autocorrect: false,
                                enableSuggestions: false,
                                maxLength: 64,
                                decoration: InputDecoration(labelText: t('Authenticator or recovery code if enabled', 'رمز المصادقة أو الاسترداد إن فُعّل')),
                              ),
                              CheckboxListTile(
                                key: const Key('privacy-contact-consent'),
                                value: contactConfirmed,
                                onChanged: (value) => setState(() => contactConfirmed = value == true),
                                title: Text(t('I agree to remove optional phone data', 'أوافق على إزالة بيانات الهاتف الاختيارية')),
                              ),
                              FilledButton(
                                key: const Key('privacy-contact-submit'),
                                onPressed: contactConfirmed && !sending && !loading
                                    ? () => minimizeContact(row['id'] as int) : null,
                                child: Text(t('Confirm optional phone removal', 'تأكيد إزالة الهاتف الاختياري')),
                              ),
                              TextButton(
                                onPressed: () => setState(clearContact),
                                child: Text(t('Cancel', 'إلغاء')),
                              ),
                            ],
                          ],
                          if (row['kind'] == 'erasure' &&
                              const {'pending', 'reviewing', 'blocked_external'}.contains(row['status'])) ...[
                            TextButton(
                              key: ValueKey('privacy-security-open-${row['id']}'),
                              onPressed: sending || loading ? null : () {
                                if (rejectStale()) return;
                                setState(() {
                                  clearSecurity();
                                  clearContact();
                                  securityCase = row['id'] as int;
                                });
                              },
                              child: Text(t('Secure account before erasure', 'تأمين الحساب قبل الحذف')),
                            ),
                            if (securityCase == row['id']) ...[
                              Text(t(
                                'Optional: discard prepared personal copies and end all sessions. Your account and source records remain; sign in again afterward.',
                                'اختياري: إتلاف النسخ الشخصية المعدة وإنهاء جميع الجلسات. يبقى حسابك والسجلات الأصلية؛ سجّل الدخول مجدداً بعد ذلك.',
                              )),
                              TextField(
                                key: const Key('privacy-security-password'),
                                controller: securityPassword,
                                obscureText: true,
                                autocorrect: false,
                                enableSuggestions: false,
                                maxLength: 128,
                                decoration: InputDecoration(labelText: t('Current password', 'كلمة المرور الحالية')),
                              ),
                              TextField(
                                key: const Key('privacy-security-factor'),
                                controller: securityFactor,
                                obscureText: true,
                                autocorrect: false,
                                enableSuggestions: false,
                                maxLength: 64,
                                decoration: InputDecoration(labelText: t('Authenticator or recovery code if enabled', 'رمز المصادقة أو الاسترداد إن فُعّل')),
                              ),
                              CheckboxListTile(
                                key: const Key('privacy-security-consent'),
                                value: securityConfirmed,
                                onChanged: (value) => setState(() => securityConfirmed = value == true),
                                title: Text(t('I agree to discard copies and revoke sessions', 'أوافق على إتلاف النسخ وإلغاء الجلسات')),
                              ),
                              FilledButton(
                                key: const Key('privacy-security-submit'),
                                onPressed: securityConfirmed && !sending && !loading
                                    ? () => secureErasure(row['id'] as int) : null,
                                child: Text(t('Confirm security step', 'تأكيد خطوة الأمان')),
                              ),
                              TextButton(onPressed: () => setState(clearSecurity),
                                child: Text(t('Cancel', 'إلغاء'))),
                            ],
                          ],
                        ],
                      ),
                    ),
                  ),
                Row(
                  children: [
                    TextButton(
                      onPressed: loading || sending || page <= 1
                          ? null
                          : () => refresh(page - 1),
                      child: Text(t('Previous', 'السابق')),
                    ),
                    Text(page.toString() + ' / ' + lastPage.toString()),
                    TextButton(
                      onPressed: loading || sending || page >= lastPage
                          ? null
                          : () => refresh(page + 1),
                      child: Text(t('Next', 'التالي')),
                    ),
                  ],
                ),
              ],
            ),
    ),
  );
}
