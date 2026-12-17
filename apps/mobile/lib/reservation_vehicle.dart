import 'dart:async';
import 'package:flutter/material.dart';
import 'api.dart';
import 'strings.dart';

/// Garage selection describes compatibility, not charging authorization.
class ReservationVehiclePicker extends StatefulWidget {
  final EvApi api;
  final String connector;
  final VoidCallback onExpired;
  const ReservationVehiclePicker({
    super.key,
    required this.api,
    required this.connector,
    required this.onExpired,
  });
  @override
  State<ReservationVehiclePicker> createState() =>
      _ReservationVehiclePickerState();
}

class _ReservationVehiclePickerState extends State<ReservationVehiclePicker> with WidgetsBindingObserver {
  final vehicles = <Map<String, dynamic>>[];
  int page = 0, last = 1, generation = 0;
  bool loading = false;
  Object? error;
  late bool Function() accountFence;
  bool _backgroundHidden = false, _expiredNotified = false;
  bool _foreground = true;
  StreamSubscription<int>? sessionEvents;
  bool get _sameSession => !_expiredNotified && accountFence();

  void observeSession() {
    final api = widget.api, fence = accountFence;
    sessionEvents = api.sessionEvents.listen((_) {
      if (mounted && identical(api, widget.api) &&
          identical(fence, accountFence) && !fence()) {
        _clearPrivate();
        _notifyExpired();
      }
    });
  }
  String t(String en, String ar) => EvStrings.of(context).arabic ? ar : en;

  void _clearPrivate({bool background = false}) {
    generation++;
    if (!mounted) return;
    setState(() {
      vehicles.clear();
      page = 0;
      last = 1;
      loading = false;
      error = null;
      _backgroundHidden = background;
    });
  }

  void _notifyExpired() {
    if (_expiredNotified) return;
    _expiredNotified = true;
    widget.onExpired();
  }

  bool scopedSelection(
    EvApi source, bool Function() fence, String connector,
    int epoch,
  ) => mounted && _foreground && !loading && !_backgroundHidden && _sameSession &&
      identical(widget.api, source) &&
      identical(accountFence, fence) &&
      widget.connector == connector &&
      generation == epoch && fence();

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _foreground = state == AppLifecycleState.resumed;
    if (!_foreground) {
      _clearPrivate(background: true);
    } else if (!_sameSession) {
      _clearPrivate();
      _notifyExpired();
    } else if (mounted) {
      setState(() {});
    }
  }
  @override
  void initState() {
    super.initState();
    accountFence = widget.api.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    // First mount during a hidden or inactive OS window must not fetch the
    // previous customer's private garage or briefly expose its controls.
    _backgroundHidden = lifecycle != null &&
        lifecycle != AppLifecycleState.resumed;
    _foreground = !_backgroundHidden;
    WidgetsBinding.instance.addObserver(this);
    observeSession();
    if (_foreground) load(1);
  }

  @override
  void didUpdateWidget(covariant ReservationVehiclePicker oldWidget) {
    super.didUpdateWidget(oldWidget);
    final apiChanged = !identical(oldWidget.api, widget.api);
    if (!apiChanged && !_sameSession) {
      // A connector change or ordinary rebuild cannot adopt credentials
      // rotated within the same client while this booking dialog is open.
      generation++;
      vehicles.clear();
      page = 0; last = 1; loading = false; error = null;
      return;
    }
    if (!apiChanged && oldWidget.connector == widget.connector) return;
    // The dialog State can be reused for a different account or connector.
    // Never show the prior actor's garage while a new GET is pending.
    generation++;
    if (apiChanged) {
      sessionEvents?.cancel();
      accountFence = widget.api.sessionFence();
      _expiredNotified = false;
      observeSession();
    }
    vehicles.clear();
    page = 0;
    last = 1;
    loading = false;
    error = null;
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    _backgroundHidden = lifecycle != null &&
        lifecycle != AppLifecycleState.resumed;
    _foreground = !_backgroundHidden;
    final view = generation;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted && _foreground && !_backgroundHidden && _sameSession &&
          view == generation) load(1);
    });
  }

  Future<void> load(int target) async {
    if (!mounted || !_foreground || loading || target < 1 || target > 100000) return;
    if (!_sameSession) {
      _clearPrivate();
      _notifyExpired();
      return;
    }
    final request = ++generation;
    final fence = accountFence;
    setState(() {
      loading = true;
      error = null;
      _backgroundHidden = false;
      if (target == 1) {
        vehicles.clear();
        page = 0;
        last = 1;
      }
    });
    try {
      final response = await widget.api.request(
        'vehicles',
        query: {'connector_type': widget.connector, 'page': '$target'},
      );
      if (!mounted || request != generation || _backgroundHidden) return;
      if (!fence() || !_sameSession) {
        _clearPrivate();
        _notifyExpired();
        return;
      }
      final data = ApiPage.fromJson(response, (row) => row);
      final ids = <int>{for (final v in vehicles) v['id'] as int};
      if (data.current != target || data.last < target || data.last > 100000 ||
          data.total < data.items.length || (data.total == 0 && data.last != 1) ||
          data.items.any((v) => v['id'] is! int || v['id'] < 1 ||
              !ids.add(v['id'] as int) || v['name'] is! String ||
              v['connector_type'] is! String)) {
        throw const FormatException('Inconsistent garage page.');
      }
      setState(() {
        if (target == 1) vehicles.clear();
        vehicles.addAll(
          data.items.where((v) => v['connector_type'] == widget.connector),
        );
        page = data.current;
        last = data.last;
      });
    } catch (e) {
      if (!mounted || request != generation || _backgroundHidden) return;
      if (!fence() || !_sameSession ||
          (e is ApiException && [401, 419].contains(e.status))) {
        _clearPrivate();
        _notifyExpired();
        return;
      }
      setState(() => error = e);
    } finally {
      if (mounted && request == generation && !_backgroundHidden && fence()) {
        setState(() => loading = false);
      }
    }
  }

  @override
  void dispose() {
    generation++;
    sessionEvents?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    vehicles.clear();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final showPrivate = _sameSession && _foreground && !_backgroundHidden;
    final source = widget.api, connector = widget.connector;
    final fence = accountFence, epoch = generation;
    bool active() => scopedSelection(source, fence, connector, epoch);
    bool mayRefreshHidden() => mounted && _backgroundHidden &&
        _foreground && !loading &&
        identical(widget.api, source) &&
        identical(accountFence, fence) &&
        widget.connector == connector &&
        generation == epoch && fence();
    return AlertDialog(
    title: Text(t('Choose your vehicle', 'اختر مركبتك')),
    content: SizedBox(
      width: 420,
      height: MediaQuery.sizeOf(context).height * .45,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            t(
              'Garage connector must match ${widget.connector}. Charging requires separate authorization.',
              'يجب أن يتوافق موصل المركبة مع ${widget.connector}. يتطلب الشحن تفويضاً منفصلاً.',
            ),
          ),
          if (!_sameSession)
            Semantics(liveRegion: true, child: Text(t('Session changed. Reopen your garage.', 'تغيرت الجلسة. افتح مرآبك من جديد.'))),
          if (_backgroundHidden)
            Text(t('Garage hidden. Refresh to reload.', 'تم إخفاء المرآب. حدّث لإعادة التحميل.')),
          if (_backgroundHidden && _sameSession)
            TextButton(
              onPressed: () {
                if (mayRefreshHidden()) load(1);
              },
              child: Text(t('Refresh garage', 'تحديث المرآب')),
            ),
          if (loading && showPrivate) Semantics(liveRegion: true, child: LinearProgressIndicator(
            semanticsLabel: t('Loading compatible vehicles', 'جارٍ تحميل المركبات المتوافقة'),
          )),
          if (error != null && showPrivate) Semantics(liveRegion: true,
            child: Text(EvStrings.of(context).t(errorKey(error!)))),
          if (showPrivate && !loading && error == null && vehicles.isEmpty)
            Text(
              t(
                'No compatible vehicle in your garage.',
                'لا توجد مركبة متوافقة في مرآبك.',
              ),
            ),
          Expanded(
            child: ListView(
              children: [
                if (showPrivate) for (final vehicle in vehicles)
                  ListTile(
                    title: Text('${vehicle['name']}'),
                    subtitle: Text('${vehicle['connector_type']}'),
                    onTap: loading || !showPrivate
                        ? null
                        : () {
                            if (active()) Navigator.pop(
                              context, Map<String, dynamic>.from(vehicle),
                            );
                          },
                  ),
              ],
            ),
          ),
          if (error != null && showPrivate)
            TextButton(
              onPressed: loading ? null : () {
                if (active()) load(page == 0 ? 1 : page + 1);
              },
              child: Text(t('Retry vehicles', 'إعادة محاولة تحميل المركبات')),
            ),
          if (showPrivate && page < last)
            TextButton(
              onPressed: loading ? null : () {
                if (active()) load(page + 1);
              },
              child: Text(t('More vehicles', 'المزيد من المركبات')),
            ),
        ],
      ),
    ),
    actions: [
      TextButton(
        onPressed: loading || !showPrivate
            ? null
            : () {
                if (active()) Navigator.pop(context, {'add_vehicle': true});
              },
        child: Text(t('Open garage', 'فتح المرآب')),
      ),
      TextButton(
        onPressed: loading || !showPrivate
            ? null
            : () {
                if (active()) Navigator.pop(context, {'unassigned': true});
              },
        child: Text(t('Continue without a vehicle', 'المتابعة دون ربط مركبة')),
      ),
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: Text(t('Cancel', 'إلغاء')),
      ),
    ],
  );
  }
}
