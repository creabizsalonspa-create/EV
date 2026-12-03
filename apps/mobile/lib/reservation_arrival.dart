import 'dart:async';
import 'package:flutter/material.dart';
import 'api.dart';
import 'strings.dart';
import 'reservation_times.dart';

class ReservationArrivalButton extends StatefulWidget {
  final EvApi api;
  final int reservationId;
  final int? customerId;
  final Future<void> Function() onChanged;
  final VoidCallback onExpired;
  final bool disabled;
  final bool Function()? currentReservation;
  const ReservationArrivalButton({
    super.key,
    required this.api,
    required this.reservationId,
    this.customerId,
    required this.onChanged,
    required this.onExpired,
    this.disabled = false,
    this.currentReservation,
  });
  @override
  State<ReservationArrivalButton> createState() =>
      _ReservationArrivalButtonState();
}

class _ReservationArrivalButtonState extends State<ReservationArrivalButton>
    with WidgetsBindingObserver {
  bool busy = false, foreground = true;
  Object? error;
  int generation = 0;
  late bool Function() authorized;
  StreamSubscription<int>? sessionSubscription;
  bool confirming = false;
  bool receiptUnconfirmed = false;
  bool receiptRecorded = false;
  void subscribeSession() {
    final api = widget.api;
    sessionSubscription = api.sessionEvents.listen((_) {
      if (mounted && identical(widget.api,api) && !authorized()) {
        setState(() { busy = false; error = null; confirming = false; });
      }
    });
  }

  @override
  void initState() {
    super.initState();
    authorized = widget.api.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    subscribeSession();
  }

  @override
  void didUpdateWidget(covariant ReservationArrivalButton oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(widget.api, oldWidget.api) ||
        widget.reservationId != oldWidget.reservationId ||
        widget.customerId != oldWidget.customerId ||
        !authorized()) {
      generation++;
      if (!identical(oldWidget.api,widget.api)) {
        unawaited(sessionSubscription?.cancel());
        authorized = widget.api.sessionFence();
        subscribeSession();
      }
      busy = false;
      confirming = false;
      receiptUnconfirmed = false;
      receiptRecorded = false;
      error = null;
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final resumed = state == AppLifecycleState.resumed;
    if (foreground == resumed) return;
    foreground = resumed;
    generation++;
    if (mounted) {
      setState(() {
        busy = false;
        confirming = false;
        error = null;
      });
    }
  }

  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    unawaited(sessionSubscription?.cancel());
    super.dispose();
  }

  bool scoped(
    EvApi api, bool Function() fence, int reservation, int epoch,
  ) => mounted && foreground && generation == epoch &&
      identical(widget.api, api) &&
      identical(authorized, fence) &&
      widget.reservationId == reservation && fence() &&
      (widget.currentReservation?.call() ?? true);

  Future<void> checkIn() async {
    final api = widget.api;
    final fence = authorized;
    final reservation = widget.reservationId;
    final confirmationEpoch = generation;
    final parentScope = widget.currentReservation;
    bool parentCurrent() => parentScope?.call() ?? true;
    final onChanged = widget.onChanged;
    final onExpired = widget.onExpired;
    bool consentValid() => parentCurrent() && scoped(api, fence, reservation, confirmationEpoch);
    if (widget.disabled || busy || confirming || receiptUnconfirmed || !consentValid()) return;
    setState(() => confirming = true);
    final yes = await showDialog<bool>(
      context: context,
      builder: (dialog) => AlertDialog(
        title: Text(arrivalText(dialog, 'title')),
        content: Text(arrivalText(dialog, 'consent')),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialog, false),
            child: Text(EvStrings.of(dialog).t('cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(dialog, true),
            child: Text(EvStrings.of(dialog).t('confirm')),
          ),
        ],
      ),
    );
    // Explicit approval belongs to the exact original reservation and
    // authenticated customer, never an account that replaced the widget
    // while the operating-system dialog or Flutter route was open.
    if (!consentValid()) {
      if (mounted && generation == confirmationEpoch &&
          identical(widget.api, api) && identical(authorized, fence) &&
          widget.reservationId == reservation && (!fence() || !parentCurrent())) {
        // Repaint the retired button after a credential change without
        // granting the replacement account access to the former consent.
        setState(() {
          generation++;
          busy = false;
          confirming = false;
          error = null;
        });
      }
      return;
    }
    setState(() => confirming = false);
    if (yes != true || widget.disabled || busy) return;
    final operationEpoch = ++generation;
    bool current() => parentCurrent() && scoped(api, fence, reservation, operationEpoch);
    setState(() {
      busy = true;
      receiptUnconfirmed = true;
      receiptRecorded = false;
      error = null;
    });
    try {
      final receipt = await api.request(
        'reservations/$reservation/check-in',
        method: 'POST',
        body: {'self_reported_arrival': true},
      );
      if (!current()) return;
      final row = receipt is Map ? receipt['reservation'] : null;
      final confirmed = receipt is Map &&
          receipt['evidence'] == 'SELF_REPORTED' &&
          receipt['physical_presence_verified'] == false &&
          receipt['replayed'] is bool &&
          row is Map && row['id'] is int && row['id'] == reservation &&
          row['user_id'] is int && row['user_id'] > 0 &&
          (widget.customerId == null || row['user_id'] == widget.customerId) &&
          serverUtcTime(context, row['checked_in_at']) != '—';
      if (!confirmed) return;
      setState(() => receiptRecorded = true);
      await onChanged();
    } catch (e) {
      if (current()) {
        setState(() => error = e);
        if (e is ApiException && [401, 419].contains(e.status)) {
          onExpired();
        }
      } else if (mounted && foreground && generation == operationEpoch &&
          identical(widget.api,api) && identical(authorized,fence) &&
          widget.reservationId == reservation && parentCurrent() &&
          (widget.currentReservation?.call() ?? true) && e is ApiException && e.endsCurrentSession) {
        onExpired();
      }
    } finally {
      if (current()) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (!foreground || !authorized() || !(widget.currentReservation?.call() ?? true)) return const SizedBox.shrink();
    final api = widget.api;
    final fence = authorized;
    final reservation = widget.reservationId;
    final epoch = generation;
    final parentScope = widget.currentReservation;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        FilledButton.tonal(
          onPressed: busy || confirming || receiptUnconfirmed || widget.disabled ? null : () {
            if ((parentScope?.call() ?? true) && scoped(api, fence, reservation, epoch)) checkIn();
          },
          child: Text(arrivalText(context, 'title')),
        ),
        if (receiptUnconfirmed) ...[
          Semantics(liveRegion: true, child: Text(arrivalText(context, receiptRecorded ? 'recordedRefresh' : 'unconfirmed'))),
          TextButton(
            onPressed: busy || widget.disabled ? null : () async {
              if (!(parentScope?.call() ?? true) ||
                  !scoped(api, fence, reservation, epoch) || busy) return;
              setState(() => busy = true);
              try {
                await widget.onChanged();
              } catch (e) {
                if (scoped(api, fence, reservation, epoch)) setState(() => error = e);
              } finally {
                if (scoped(api, fence, reservation, epoch)) setState(() => busy = false);
              }
            },
            child: Text(EvStrings.of(context).t('refresh')),
          ),
        ],
        if (busy) LinearProgressIndicator(semanticsLabel: EvStrings.of(context).t('loading')),
        if (error != null) Semantics(liveRegion: true, child: Text(EvStrings.of(context).t(errorKey(error!)))),
      ],
    );
  }
}

String arrivalText(BuildContext context, String key) =>
    (Localizations.localeOf(context).languageCode == 'ar'
        ? arrivalAr
        : arrivalEn)[key] ??
    key;
const arrivalEn = {
  'title': 'Check in',
  'consent':
      'Record your arrival for this reservation? This is self-reported, does not verify physical presence, extend the slot or start charging.',
  'reported': 'Self-reported arrival recorded',
  'unconfirmed': 'Arrival not confirmed. Refresh reservation history before retrying.',
  'recordedRefresh': 'Arrival recorded. Refresh reservation history for the current status.',
  'unused': 'Reservation window ended without a linked charging session',
};
const arrivalAr = {
  'title': 'تسجيل الوصول',
  'consent':
      'هل تريد تسجيل وصولك لهذا الحجز؟ هذا إبلاغ ذاتي لا يثبت الوجود الفعلي ولا يمدد الموعد ولا يبدأ الشحن.',
  'reported': 'سُجل الوصول بإبلاغ ذاتي',
  'unconfirmed': 'لم يتم تأكيد تسجيل الوصول. حدّث سجل الحجز قبل المحاولة مجدداً.',
  'recordedRefresh': 'تم تسجيل الوصول. حدّث سجل الحجز لمعرفة الحالة الحالية.',
  'unused': 'انتهى موعد الحجز دون جلسة شحن مرتبطة',
};
