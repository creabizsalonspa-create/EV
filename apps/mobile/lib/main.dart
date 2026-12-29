import 'dart:async';
import 'account_recovery.dart';
import 'licensed_discovery.dart';
import 'unified_discovery.dart';
import 'session_cost.dart';
import 'precharge_pricing.dart';
import 'vendor_campaigns.dart';
import 'admin_campaign_review.dart';
import 'provider_disputes.dart';
import 'privacy_requests.dart';
import 'phone_verification.dart';
import 'account_second_factor.dart';
import 'vendor_forms.dart';
import 'vehicle_model_catalog.dart';
import 'vehicle_manual_soc.dart';
import 'reservation_vehicle.dart';
import 'reservation_policy.dart';
import 'reservation_times.dart';
import 'reservation_intent.dart';
import 'vehicle_driver_preferences.dart';
import 'vehicle_battery.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'api.dart';
import 'catalog.dart';
import 'connector_choices.dart';
import 'reservation_arrival.dart';
import 'roaming.dart';
import 'ocpi_operations.dart';
import 'invoice_history.dart';
import 'payment_recovery.dart';
import 'loyalty.dart';
import 'partner_rewards.dart';
import 'referrals.dart';
import 'financial_documents.dart';
import 'financial_analytics.dart';
import 'finance_approval_queue.dart';
import 'hosted_checkout.dart';
import 'refund_requests.dart';
import 'vendor_finance.dart';
import 'corporate_billing.dart';
import 'recurring_payments.dart';
import 'subscriptions.dart';
import 'payment_cases.dart';
import 'tariffs.dart';
import 'preferences.dart';
import 'strings.dart';
import 'support.dart';
import 'fleet.dart';
import 'sessions.dart';
import 'vendor_inventory.dart';
import 'vendor_company.dart' show registerVendorDocumentLicenses;
import 'session_vault.dart';
import 'rider_access.dart';
import 'navigation_links.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  final preferences = AppPreferences(DevicePreferenceStore());
  await preferences.load();
  runApp(EvApp(preferences: preferences));
}

class EvApp extends StatefulWidget {
  final AppPreferences? preferences;
  final EvApi? api;
  const EvApp({super.key, this.preferences, this.api});
  @override
  State<EvApp> createState() => _EvAppState();
}

class _EvAppState extends State<EvApp> with WidgetsBindingObserver {
  late final AppPreferences preferences;
  bool _privacyHidden = false;
  @override
  void initState() {
    super.initState();
    // Cover the first frame when mount follows an existing OS overlay.
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    _privacyHidden = lifecycle != null && lifecycle != AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    registerVendorDocumentLicenses();
    preferences = widget.preferences ?? AppPreferences(DevicePreferenceStore());
    if (!preferences.ready) preferences.load();
  }

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: preferences,
    builder: (context, _) => MaterialApp(
      title: 'Crea-Biz EV',
      // The builder wraps Navigator, so all authenticated routes, dialogs and
      // bottom sheets are covered rather than only the root Workspace.
      builder: (context, child) {
        final routeContent =
            const bool.fromEnvironment('EV_LOCAL_DEMO') &&
                !const bool.fromEnvironment('dart.vm.product') &&
                !const bool.fromEnvironment('dart.vm.profile')
            ? Column(
                children: [
                  const LocalDemoNotice(),
                  Expanded(child: child ?? const SizedBox.shrink()),
                ],
              )
            : child ?? const SizedBox.shrink();
        return Stack(
          fit: StackFit.expand,
          children: [
            ExcludeSemantics(
              key: const Key('privacy-content-semantics'),
              excluding: _privacyHidden,
              child: IgnorePointer(
                key: const Key('privacy-content-input'),
                ignoring: _privacyHidden,
                child: routeContent,
              ),
            ),
            if (_privacyHidden)
              Positioned.fill(
                child: ColoredBox(
                  key: const Key('privacy-shield'),
                  color: Colors.black,
                  child: Center(
                    child: Semantics(
                      liveRegion: true,
                      label: EvStrings.of(context).t('privacyScreenHidden'),
                      child: const Icon(
                        Icons.lock_outline,
                        color: Colors.white,
                        size: 56,
                      ),
                    ),
                  ),
                ),
              ),
          ],
        );
      },

      themeMode: preferences.theme,
      locale: preferences.locale,
      supportedLocales: preferences.supportedLocales,
      localizationsDelegates: const [
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      theme: theme(Brightness.light),
      darkTheme: theme(Brightness.dark),
      home: preferences.ready
          ? Workspace(preferences: preferences, initialApi: widget.api)
          : const Scaffold(body: Center(child: CircularProgressIndicator())),
    ),
  );
  ThemeData theme(Brightness brightness) => ThemeData(
    colorScheme: ColorScheme.fromSeed(
      seedColor: const Color(0xff126b63),
      brightness: brightness,
    ),
    useMaterial3: true,
    inputDecorationTheme: const InputDecorationTheme(
      border: OutlineInputBorder(
        borderRadius: BorderRadius.all(Radius.circular(12)),
      ),
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(minimumSize: const Size(48, 48)),
    ),
    cardTheme: const CardThemeData(
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.all(Radius.circular(20)),
      ),
    ),
  );
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    // Hide the Flutter route tree on lifecycle notification; native launchers
    // independently cover app-switcher transitions. Preserve Navigator state.
    final hidden = state != AppLifecycleState.resumed;
    if (hidden == _privacyHidden || !mounted) return;
    if (hidden) FocusManager.instance.primaryFocus?.unfocus();
    setState(() => _privacyHidden = hidden);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    if (widget.preferences == null) preferences.dispose();
    super.dispose();
  }
}

/// Visible on every route in explicitly compiled local demo builds only.
class LocalDemoNotice extends StatelessWidget {
  const LocalDemoNotice({super.key});
  @override
  Widget build(BuildContext context) => Material(
    color: Theme.of(context).colorScheme.tertiaryContainer,
    child: SafeArea(
      bottom: false,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
        child: Text(
          EvStrings.of(context).t('localDemoNotice'),
          textAlign: TextAlign.center,
        ),
      ),
    ),
  );
}

class Workspace extends StatefulWidget {
  final AppPreferences preferences;
  final EvApi? initialApi;
  const Workspace({super.key, required this.preferences, this.initialApi});
  @override
  State<Workspace> createState() => _WorkspaceState();
}

class _WorkspaceState extends State<Workspace> with WidgetsBindingObserver {
  EvApi? api;
  Account? account;
  String? error;
  String? message;
  bool busy = false;
  bool keepSignedIn = false, restoring = false, restoreFailed = false;
  int tab = 0;
  int recordPage = 1, recordLast = 1, recordTotal = 0;
  int _recordRequestGeneration = 0;
  int _publishedRecordGeneration = -1;
  int _performGeneration = 0;
  int _reservationLifecycleGeneration = 0;
  int _nativeNavigationGeneration = 0;
  final email = TextEditingController(),
      password = TextEditingController(),
      name = TextEditingController(),
      secondFactorCode = TextEditingController();
  final loginForm = GlobalKey<FormState>();
  final catalogKey = GlobalKey<CatalogViewState>();
  final supportKey = GlobalKey<SupportViewState>();
  final reservationIntents = ReservationIntentKeys();
  Object? _bookingConsent;
  bool registering = false;
  List<Map<String, dynamic>> records = [];
  static const screens = [
    'discover',
    'reservations',
    'sessions',
    'garage',
    'support',
    'fleet',
  ];
  static const endpoints = [
    'stations',
    'reservations',
    'simulations',
    'vehicles',
    'support',
    'fleets',
  ];
  EvStrings get s => EvStrings.of(context);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    NativeNavigationBridge.pending.addListener(_onNavigationAvailable);
    NativeNavigationBridge.start();
    if (widget.initialApi != null) {
      api = widget.initialApi;
      unawaited(restoreSaved().then((_) {
        if (mounted) _refreshLanguages();
      }));
      return;
    }
    const origin = String.fromEnvironment('EV_API_BASE_URL');
    try {
      if (origin.isEmpty) throw ArgumentError('Missing service origin');
      final uri = Uri.parse(origin);
      api = EvApi(
        uri,
        vault: uri.scheme == 'https' ? DeviceSessionVault() : null,
      );
      unawaited(restoreSaved().then((_) {
        if (mounted) _refreshLanguages();
      }));
    } on ArgumentError {
      error = 'serviceUnavailable';
    }
  }

  void _refreshLanguages() {
    final client = api;
    if (client == null) return;
    unawaited(
      widget.preferences.refreshLanguages(() => client.request(
        'regions',
        query: const {'include': 'languages'},
      ).timeout(const Duration(seconds: 5))),
    );
  }

  void _onNavigationAvailable() {
    // A newer link or lifecycle transition supersedes all older responses.
    // Native platform requests can complete in any order.
    final generation = ++_nativeNavigationGeneration;
    // Navigation must wait until Flutter has mounted the Navigator, restored
    // identity and returned to the foreground.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || restoring ||
          generation != _nativeNavigationGeneration) return;
      final lifecycle = WidgetsBinding.instance.lifecycleState;
      if (lifecycle == null || lifecycle == AppLifecycleState.resumed)
        _consumeNavigation(generation);
    });
    // A native channel notification does not inherently schedule a Flutter
    // frame. Ensure the foreground navigation signal is consumed even when
    // no widget was otherwise about to rebuild.
    WidgetsBinding.instance.scheduleFrame();
  }

  Future<void> _consumeNavigation(int generation) async {
    final requestApi = api;
    final owner = account;
    final fence = requestApi?.sessionFence();
    final target = await NativeNavigationBridge.consume();
    // The app can background while the platform response is in flight.
    // A pre-await foreground check alone is not sufficient.
    final lifecycleAfterRead = WidgetsBinding.instance.lifecycleState;
    if ((lifecycleAfterRead != null &&
            lifecycleAfterRead != AppLifecycleState.resumed) ||
        !mounted || generation != _nativeNavigationGeneration ||
        target == null || owner == null || busy ||
        !identical(api, requestApi) || fence == null || !fence() ||
        account?.id != owner.id || account?.role != owner.role ||
        !['customer', 'vendor'].contains(owner.role)) return;

    // A shared external URL never supplies record IDs, credentials, payment
    // outcomes, commands, or an authorization decision.
    // These are the same six tabs available through ordinary navigation for
    // either signed-in role. Individual screens still enforce role-scoped
    // reads and customer-only actions independently of this route hint.
    Navigator.of(context).popUntil((route) => route.isFirst);
    _recordRequestGeneration++;
    setState(() {
      tab = target;
      records = [];
      recordPage = recordLast = 1;
      recordTotal = 0;
      error = null;
      message = null;
    });
    if (target == 1 || target == 3) perform(load);
  }

  Future<void> restoreSaved() async {
    final requestApi = api;
    if (requestApi == null || !requestApi.canRemember) {
      _onNavigationAvailable(); // Discard cold links when signed out.
      return;
    }
    final generation = _performGeneration;
    bool current() =>
        mounted &&
        generation == _performGeneration &&
        identical(api, requestApi) &&
        account == null;
    setState(() {
      busy = true;
      restoring = true;
      restoreFailed = false;
      error = null;
    });
    try {
      final user = await requestApi.restoreSession();
      // Restoring a native cookie jar can outlive logout or a fresh login.
      // Never publish its previous identity after the workspace was reset.
      if (current())
        setState(() {
          account = user;
          keepSignedIn = requestApi.remembered;
        });
    } catch (e) {
      if (current())
        setState(() {
          error = errorKey(e);
          restoreFailed = true;
        });
    } finally {
      if (mounted && generation == _performGeneration &&
          identical(api, requestApi)) {
        setState(() {
          busy = false;
          restoring = false;
        });
        _onNavigationAvailable();
      }
    }
  }

  void resetSession() {
    _nativeNavigationGeneration++;
    _recordRequestGeneration++;
    _performGeneration++;
    reservationIntents.clear();
    _bookingConsent = null;
    if (!mounted) return;
    Navigator.of(context).popUntil((route) => route.isFirst);
    setState(() {
      account = null;
      busy = false;
      restoring = false;
      keepSignedIn = false;
      restoreFailed = false;
      records = [];
      tab = 0;
      name.clear();
      password.clear();
      secondFactorCode.clear();
      email.clear();
      message = null;
    });
  }

  void expiredSession() {
    resetSession();
    if (mounted) setState(() => error = 'expired');
  }

  Future<void> perform(Future<void> Function() task) async {
    if (busy || api == null) return;
    final generation = _performGeneration;
    setState(() {
      busy = true;
      error = null;
      message = null;
    });
    try {
      await task();
    } catch (e) {
      // A session reset permits the next account to sign in immediately.
      // The previous account's late failure must not clear its session or
      // overwrite its error/message after that change.
      if (generation == _performGeneration && mounted) {
        if (e is ApiException && (e.status == 401 || e.status == 419)) {
          resetSession();
        }
        if (mounted) setState(() => error = errorKey(e));
      }
    } finally {
      if (mounted && generation == _performGeneration) {
        setState(() => busy = false);
      }
    }
  }

  Future<void> load({int page = 1}) async {
    if ([0, 2, 4, 5].contains(tab) || account == null || api == null) return;
    final requestApi = api!;
    final owner = account!;
    final currentSession = requestApi.sessionFence();
    final selectedTab = tab;
    final generation = ++_recordRequestGeneration;
    final data = await requestApi.request(
      endpoints[selectedTab],
      query: {'page': '$page'},
    );
    final parsed = ApiPage.fromJson(data, (row) => row);
    // Two in-flight GETs can finish out of order, even if UI actions are
    // disabled while a normal load runs. Never publish an older page or a
    // previous identity's private rows after revocation/account switching.
    if (!mounted ||
        generation != _recordRequestGeneration ||
        tab != selectedTab ||
        !identical(api, requestApi) ||
        !currentSession() ||
        account?.id != owner.id ||
        account?.role != owner.role) return;
    setState(() {
      records = parsed.items;
      _publishedRecordGeneration = generation;
      recordPage = parsed.current;
      recordLast = parsed.last;
      recordTotal = parsed.total;
    });
  }

  Future<void> login() async {
    if (!loginForm.currentState!.validate()) return;
    final requestApi = api;
    if (requestApi == null || busy) return;
    final generation = _performGeneration;
    bool currentAttempt() =>
        mounted &&
        generation == _performGeneration &&
        identical(api, requestApi) &&
        account == null;
    final factor = secondFactorCode.text.trim();
    secondFactorCode.clear();
    await perform(() async {
      final user = !registering && factor.isNotEmpty
          ? await requestApi.signInWithFactor(
              email.text.trim(), password.text, factor)
          : await requestApi.signIn(
              email.text.trim(), password.text,
              name: registering ? name.text.trim() : null);
      // An old login may finish after a forced session reset or a new login.
      // Never clear the newer form or publish the older account.
      if (!currentAttempt()) return;
      password.clear();
      if (user.role == 'admin') {
        await requestApi.signOut();
        if (currentAttempt()) setState(() => error = 'webAdmin');
        return;
      }
      if (keepSignedIn) {
        try {
          final saved = await requestApi.rememberSession();
          if (!currentAttempt()) return;
          if (!saved) {
            keepSignedIn = false;
            setState(() => message = 'sessionNotSaved');
          }
        } on SessionStorageException {
          if (!currentAttempt()) return;
          keepSignedIn = false;
          setState(() => message = 'sessionNotSaved');
        }
      }
      if (!currentAttempt()) return;
      _recordRequestGeneration++;
      setState(() {
        account = user;
        tab = 0;
        records = [];
      });
      // A resume-time policy read may have failed during the sign-in fence.
      // Refresh only after the accepted session has been published.
      _refreshLanguages();
    });
  }

  Future<Map<String, dynamic>?> entry(
    String title,
    Map<String, String> fields,
  ) => showDialog<Map<String, dynamic>>(
    context: context,
    builder: (_) => EntryDialog(title: title, fields: fields),
  );
  Future<void> create() async {
    final requestApi = api;
    final owner = account;
    if (requestApi == null || owner == null || busy) return;
    final generation = _performGeneration;
    final selectedTab = tab;
    final session = requestApi.sessionFence();
    bool current() =>
        mounted &&
        generation == _performGeneration &&
        identical(api, requestApi) &&
        session() &&
        account?.id == owner.id &&
        account?.role == owner.role &&
        tab == selectedTab;
    Map<String, String> fields;
    String path, title;
    if (tab == 0 && account?.role == 'vendor') {
      fields = {
        'name': '',
        'country': 'AE',
        'currency': 'AED',
        'timezone': 'Asia/Dubai',
        'latitude': '',
        'longitude': '',
        'connector_type': 'CCS2',
        'power_kw': '',
        'source': 'simulator',
      };
      path = 'stations';
      title = 'createStation';
    } else if (tab == 3) {
      fields = {'name': '', 'connector_type': 'CCS2'};
      path = 'vehicles';
      title = 'addVehicle';
    } else if (tab == 4) {
      fields = {'subject': '', 'body': ''};
      path = 'support';
      title = 'openTicket';
    } else {
      return;
    }
    final values = await entry(s.t(title), fields);
    if (values == null || !current()) return;
    await perform(() async {
      await requestApi.request(path, method: 'POST', body: values);
      // A completed write for a previous account must never refresh another
      // account's records or display a success notice in its workspace.
      if (!current()) return;
      if (selectedTab == 0) {
        await catalogKey.currentState?.refresh();
      } else if (selectedTab == 4) {
        await supportKey.currentState?.refresh();
      } else {
        await load();
      }
      if (current()) setState(() => message = 'saved');
    });
  }

  void chooseConnectors(Station station) {
    final sourceApi=api, actor=account?.id, role=account?.role;
    if(sourceApi==null)return;
    final fence=sourceApi.sessionFence();
    bool current()=>mounted&&identical(api,sourceApi)&&fence()&&
      account?.id==actor&&account?.role==role;
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => ConnectorChoicesView(
          station: station,
          currentSession:current,
          sessionEvents:sourceApi.sessionEvents,
          loader: (page) async {
            if(!current())throw const ApiException(409,'Session changed');
            final raw=await sourceApi.request(
              'stations/${station.id}/connectors',query:{'page':'$page'});
            if(!current())throw const ApiException(409,'Session changed');
            return ApiPage.fromJson(raw,(v)=>v);
          },
          onReserve:(selected)async {
            if(current()&&role=='customer')await reserve(selected);
          },
        ),
      ),
    );
  }

  Future<void> reserve(Station station) async {
    final owner = account?.id;
    final bookingApi = api;
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    if (!mounted || busy || _bookingConsent != null || owner == null ||
        bookingApi == null || account?.role != 'customer' ||
        (lifecycle != null && lifecycle != AppLifecycleState.resumed)) return;
    final consent = Object();
    _bookingConsent = consent;
    try {
    final terms = station.reservationTerms == null ? null : Map<String,dynamic>.from(station.reservationTerms!);
    if (terms != null && !supportedReservationTerms(terms)) {
      setState(() => error = 'reservationPolicyUnavailable'); return;
    }
    final termsVersion = terms?['version'];
    final bookingFence = bookingApi.sessionFence();
    bool current() =>
        mounted && identical(_bookingConsent, consent) &&
        (WidgetsBinding.instance.lifecycleState == null ||
         WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed) &&
        bookingFence() &&
        identical(api, bookingApi) &&
        account?.id == owner &&
        account?.role == 'customer';
    final vehicle = await showDialog<Map<String, dynamic>>(
      context: context,
      builder: (_) => ReservationVehiclePicker(
        api: bookingApi,
        connector: station.connector,
        onExpired: () { if (current()) expiredSession(); },
      ),
    );
    if (!current() || vehicle == null) return;
    final vehicleId = vehicle['id'];
    if (vehicleId != null && (vehicleId is! int || vehicleId <= 0)) return;
    if (vehicle['add_vehicle'] == true) {
      setState(() => tab = 3);
      return;
    }
    // The slot picker is explicitly UTC, so its calendar bounds must be UTC too.
    final todayUtc = reservationUtcCalendarDay(DateTime.now());
    final date = await showDatePicker(
      context: context,
      currentDate: todayUtc,
      initialDate: todayUtc.add(const Duration(days: 1)),
      firstDate: todayUtc,
      lastDate: todayUtc.add(const Duration(days: 29)),
    );
    if (date == null || !current()) return;
    final time = await showTimePicker(
      context: context,
      initialTime: const TimeOfDay(hour: 12, minute: 0),
      helpText: s.t('utcTime'),
    );
    if (time == null || !current()) return;
    if (time.minute != 0 && time.minute != 30) {
      setState(() => error = 'halfHour');
      return;
    }
    final slot = DateTime.utc(
      date.year,
      date.month,
      date.day,
      time.hour,
      time.minute,
    );
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(
          vehicle['id'] == null
              ? s.t('reserveConfirm')
              : '${s.t('reserveConfirm')} · ${vehicle['name']}',
        ),
        content: SingleChildScrollView(child: Text(
          '${station.name}${station.mappingId != null ? ' · EVSE ${station.evseNumber} · ${station.connectorNumber}' : ''}\n${reservationTime(context, {'starts_at': slot.toIso8601String()}, 'starts_at')}\n${terms == null ? s.t('reservationTerms') : reservationPolicyText(s.arabic,priceAcceptanceRequired:terms['price_acceptance_required']==true)}',
        )),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text(s.t('cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: Text(s.t('reserve')),
          ),
        ],
      ),
    );
    if (confirmed != true || !current() || busy) return;
    final startsAt = slot.toIso8601String().replaceFirst('.000Z', 'Z');
    final intentKey = reservationIntents.forBooking(
      api: bookingApi,
      ownerId: owner,
      stationId: station.id,
      mappingId: station.mappingId,
      vehicleId: vehicle['id'] as int?,
      startsAtUtc: startsAt,
      termsVersion: termsVersion as int?,
      sessionFence: bookingFence,
    );
    final payload = <String, dynamic>{
      'station_id': station.id,
      if (termsVersion != null) 'expected_reservation_terms_version': termsVersion,
      if (vehicle['id'] != null) 'vehicle_id': vehicle['id'],
      if (station.mappingId != null)
        'connector_mapping_id': station.mappingId,
      'starts_at': startsAt,
      'idempotency_key': intentKey,
    };
    await perform(() async {
      try {
        final receipt = await bookingApi.request(
          'reservations',
          method: 'POST',
          body: payload,
        );
        if (!current()) return;
        if (!reservationReceiptMatches(receipt, ownerId: owner,
            stationId: station.id, mappingId: station.mappingId,
            vehicleId: vehicleId, startsAtUtc: startsAt,
            termsVersion: termsVersion, operationKey: intentKey)) {
          throw const FormatException('Reservation receipt not confirmed');
        }
        // The booking is acknowledged independently of the follow-up list read.
        reservationIntents.acknowledge(intentKey);
      } catch (_) {
        if (!current()) return;
        rethrow;
      }
      if (!current()) return;
      if (mounted) {
        setState(() => tab = 1);
        if (station.mappingId != null && Navigator.of(context).canPop())
          Navigator.of(context).pop();
      }
      try { await load(); } catch (_) { if (current()) rethrow; }
    });
    if (current() && station.mappingId != null && error != null)
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(s.t(error!))));
    } finally {
      if (identical(_bookingConsent, consent)) _bookingConsent = null;
    }
  }

  Future<void> recovery() async {
    if (api == null || busy || account != null) return;
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) =>
      AccountRecoveryView(api: api!, initialEmail: email.text.trim())));
  }

  Future<void> revokeSessions() async {
    final currentApi = api;
    final owner = account?.id;
    if (currentApi == null || owner == null || busy) return;
    final fence = currentApi.sessionFence();
    final values = await entry(s.t('signOutEverywhere'), {'password': ''});
    if (!mounted || values == null || !fence() || !identical(api, currentApi) || account?.id != owner) return;
    await perform(() async {
      await currentApi.request('account/sessions/revoke-all', method: 'POST', body: values);
      if (!mounted || !fence() || !identical(api, currentApi) || account?.id != owner) return;
      await currentApi.forgetRevokedSession(onCleared: () {
        if (mounted && identical(api, currentApi) && account?.id == owner) resetSession();
      });
    });
  }

  Future<void> profile() async {
    final requestApi = api;
    final owner = account;
    if (requestApi == null || owner == null || busy) return;
    final session = requestApi.sessionFence();
    final generation = _performGeneration;
    final values = await entry(s.t('profile'), {'name': owner.name});
    // The dialog can outlive the identity that opened it.
    bool current() =>
        mounted &&
        generation == _performGeneration &&
        identical(api, requestApi) &&
        session() &&
        account?.id == owner.id &&
        account?.role == owner.role;
    if (values == null || !current()) return;
    await perform(() async {
      final updated = await requestApi.request(
        'profile',
        method: 'PATCH',
        body: {...values, 'locale': widget.preferences.locale.languageCode},
      );
      // A delayed PATCH response must not repopulate a revoked session,
      // including a rapid logout and re-login to the same account.
      if (!current()) return;
      setState(
        () => account = Account.fromJson(
          Map<String, dynamic>.from(updated as Map),
        ),
      );
    });
  }

  void discoverCompatible(String connector) {
    if (!mounted || account?.role != 'customer') return;
    setState(() {
      tab = 0;
    });
    catalogKey.currentState?.compatibleWith(connector);
  }

  Future<void> discoverBatteryVehicle(int id) async {
    final requestApi = api;
    final owner = account;
    if (id < 1 || requestApi == null || owner == null ||
        owner.role != 'customer' || busy) return;
    final generation = _performGeneration;
    final session = requestApi.sessionFence();
    await perform(() async {
      final values = await requestApi.request('vehicles/$id/battery-preferences');
      // Vehicle preferences are private to their original account. A late
      // response must not change another customer's discovery filters.
      if (!mounted ||
          generation != _performGeneration ||
          !identical(api, requestApi) ||
          !session() ||
          account?.id != owner.id ||
          account?.role != owner.role) return;
      discoverCompatible(values['connector_type'] as String);
    });
  }

  Widget recordCard(Map<String, dynamic> row) {
    final id = row['id'];
    final renderedApi = api, renderedOwner = account;
    final renderedSession = renderedApi?.sessionFence();
    final renderedPage = _publishedRecordGeneration;
    final renderedOperation = _performGeneration;
    final renderedLifecycle = _reservationLifecycleGeneration;
    bool reservationScope() {
      final lifecycle = WidgetsBinding.instance.lifecycleState;
      return mounted && tab == 1 &&
        (lifecycle == null || lifecycle == AppLifecycleState.resumed) &&
        renderedLifecycle == _reservationLifecycleGeneration &&
        renderedPage == _recordRequestGeneration &&
        renderedOperation == _performGeneration &&
        renderedApi != null && identical(api,renderedApi) &&
        renderedOwner?.role == 'customer' &&
        account?.id == renderedOwner?.id && account?.role == renderedOwner?.role &&
        id is int && id > 0 && records.any((item)=>identical(item,row));
    }
    bool reservationCurrent() => reservationScope() && renderedSession?.call() == true;
    VoidCallback reservationAction(Future<void> Function(EvApi) action) => () {
      if (!busy && reservationCurrent()) {
        perform(() async {
          if (reservationCurrent()) await action(renderedApi!);
        });
      }
    };
    final arrivalTime = tab == 1
        ? knownReservationTime(context, row, 'checked_in_at')
        : null;
    final unusedExpiryTime = tab == 1 && row['status'] == 'expired_unused'
        ? knownReservationTime(context, row, 'expired_unused_at')
        : null;
    final terms = row['reservation_terms_snapshot'];
    final statusKey = tab == 1 && row['status'] == 'expired_unused' &&
            unusedExpiryTime == null
        ? 'reservation_expiry_without_receipt'
        : row['status'];
    final title = tab == 1
        ? s.t('reservation', {'id': id, 'status': s.t(statusKey)})
        : tab == 2
        ? s.t('session', {'id': id, 'status': s.t(row['status'])})
        : tab == 3
        ? '${row['name']}'
        : '${row['subject']} · ${s.t(row['status'])}';
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(title, style: Theme.of(context).textTheme.titleMedium),
            if (tab == 1)
              Text(
                s.t('stationSlot', {
                  'id': row['station_id'],
                  'time': reservationTime(context, row, 'starts_at'),
                }),
              ),
            if (tab == 1 && row['vehicle_connector_type'] != null)
              Text(
                '${row['vehicle_label'] ?? (s.arabic ? 'موصل المركبة' : 'Vehicle connector')} · ${row['vehicle_connector_type']}',
              ),
            if (tab == 1 && (terms is Map || row['status'] == 'expired_unused'))
              ReservationPolicyPanel(
                terms: terms is Map ? Map<String, dynamic>.from(terms) : null,
                status: row['status'],
                hasReportedArrival: arrivalTime != null,
                hasRecordedExpiry: unusedExpiryTime != null,
              ),
            if (arrivalTime != null)
              Text('${arrivalText(context, 'reported')} · $arrivalTime'),
            if (unusedExpiryTime != null)
              Text('${s.arabic ? 'سُجّل انتهاء الحجز' : 'Expiry recorded'} · $unusedExpiryTime'),
            if (tab == 1 &&
                account?.role == 'customer' &&
                row['can_check_in'] == true)
              ReservationArrivalButton(
                key: ValueKey('arrival-$id-$renderedPage-$renderedLifecycle'),
                api: api!,
                reservationId: id as int,
                customerId: account!.id,
                disabled: busy,
                currentReservation: reservationScope,
                onChanged: () async { if (reservationCurrent()) await perform(() => load(page: recordPage)); },
                onExpired: () { if (reservationScope()) expiredSession(); },
              ),
            if (tab == 2)
              Text(
                s.t(row.containsKey('cost_projection') ? 'meterEnergyOnly' : 'energy', {
                  'energy': row['energy_wh'],
                  'total': row['total_minor'] ?? s.t('pending'),
                  'currency': row['currency'],
                }),
              ),
            if (tab == 2) SessionCostPanel(value:row['cost_projection']),
            if (tab == 3 && account?.role == 'customer')
              TextButton.icon(
                key: Key('vehicle-model-$id'),
                icon: const Icon(Icons.directions_car),
                label: Text(modelText(context, 'Vehicle model catalog', 'كتالوج طراز المركبة')),
                onPressed: busy ? null : () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => VehicleModelAssociationView(
                      api: api!, vehicleId: id as int,
                      vehicleConnector: row['connector_type'] as String,
                      onExpired: expiredSession,
                    ),
                  ),
                ),
              ),
            if (tab == 3 && account?.role == 'customer')
              TextButton.icon(
                key: Key('manual-soc-$id'),
                icon: const Icon(Icons.battery_std),
                label: Text(Localizations.localeOf(context).languageCode == 'ar'
                  ? 'تقرير البطارية اليدوي'
                  : 'Manual battery report'),
                onPressed: busy ? null : () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => VehicleManualSocView(
                      api: api!, vehicleId: id as int,
                      onExpired: expiredSession,
                    ),
                  ),
                ),
              ),
            if (tab == 3 && account?.role == 'customer')
              TextButton.icon(
                key: Key('driver-preferences-$id'),
                icon: const Icon(Icons.tune),
                label: Text(Localizations.localeOf(context).languageCode == 'ar'
                    ? 'تفضيلات الشحن' : 'Driver charging preferences'),
                onPressed: busy ? null : () => Navigator.of(context).push(
                  MaterialPageRoute<void>(builder: (_) => VehicleDriverPreferencesView(
                    api: api!, vehicleId: id as int, onExpired: expiredSession,
                  )),
                ),
              ),
            if (tab == 3 && account?.role == 'customer')
              VehicleBatteryView(
                key: ValueKey('battery-$id-${account!.id}'),
                api: api!,
                vehicleId: id as int,
                onExpired: expiredSession,
                onDiscover: discoverCompatible,
              ),
            if (tab == 3)
              Text(
                '${row['connector_type']}',
                textDirection: TextDirection.ltr,
              ),
            if (tab == 1 &&
                account?.role == 'customer' &&
                row['status'] == 'confirmed')
              Wrap(
                spacing: 8,
                children: [
                  TextButton(
                    onPressed: busy || !reservationCurrent() ? null : reservationAction((requestApi) async {
                      await requestApi.request('reservations/$id',method:'DELETE');
                      if (reservationCurrent()) await load(page:recordPage);
                    }),
                    child: Text(s.t('cancelBooking')),
                  ),
                  TextButton(
                    onPressed:busy || !reservationCurrent() ? null : reservationAction((requestApi) async { await reviewPrechargePricing(context,requestApi,id as int); }),
                    child:Text(s.arabic ? 'مراجعة سعر الشحن' : 'Review charging price'),
                  ),
                  FilledButton(
                    onPressed: busy || !reservationCurrent() ? null : reservationAction((requestApi) async {
                      final requiredPrice = row['reservation_terms_snapshot'] is Map && row['reservation_terms_snapshot']['price_acceptance_required'] == true;
                      final accepted = !requiredPrice || await reviewPrechargePricing(context,requestApi,id as int);
                      if (!reservationCurrent()) return;
                      if (!accepted) { await load(page:recordPage); return; }
                      await requestApi.request(
                        'reservations/$id/${row['csms_bound'] == true ? 'csms-start' : 'simulate-start'}',
                        method:'POST',
                      );
                      if (!reservationCurrent()) return;
                      setState(() => tab = 2);
                      await load();
                    }),
                    child: Text(
                      s.t(
                        row['csms_bound'] == true
                            ? 'startCsms'
                            : 'startSimulator',
                      ),
                    ),
                  ),
                ],
              ),
            if (tab == 2 && row['status'] == 'charging')
              TextButton(
                onPressed: busy
                    ? null
                    : () => perform(() async {
                        final requestApi = api!;
                        final owner = account!;
                        final generation = _performGeneration;
                        final session = requestApi.sessionFence();
                        await requestApi.request(
                          'simulations/$id/stop',
                          method: 'POST',
                        );
                        if (!mounted ||
                            generation != _performGeneration ||
                            !identical(api, requestApi) ||
                            !session() ||
                            account?.id != owner.id ||
                            account?.role != owner.role) return;
                        await load(page: recordPage);
                      }),
                child: Text(s.t('stopSimulation')),
              ),
          ],
        ),
      ),
    );
  }

  Widget recordsView() => RefreshIndicator(
    onRefresh: () => perform(() => load(page: recordPage)),
    child: ListView(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          s.t(screens[tab]),
          style: Theme.of(context).textTheme.headlineLarge,
        ),
        Text(s.t('development')),
        if (error != null)
          TextButton(
            onPressed: busy
                ? null
                : () => perform(() => load(page: recordPage)),
            child: Text(s.t('retry')),
          ),
        if (tab == 1 && !busy && _publishedRecordGeneration != _recordRequestGeneration && records.isNotEmpty)
          TextButton(onPressed: () => perform(() => load(page: recordPage)),
            child: Text(s.t('refresh'))),
        ...records.map(recordCard),
        if (!busy && error == null && records.isEmpty)
          Padding(padding: const EdgeInsets.all(24), child: Text(s.t('empty'))),
        Text(
          s.t('page', {
            'page': recordPage,
            'last': recordLast,
            'total': recordTotal,
          }),
        ),
        Wrap(
          spacing: 12,
          children: [
            OutlinedButton(
              onPressed: busy || recordPage <= 1
                  ? null
                  : () => perform(() => load(page: recordPage - 1)),
              child: Text(s.t('previous')),
            ),
            OutlinedButton(
              onPressed: busy || recordPage >= recordLast
                  ? null
                  : () => perform(() => load(page: recordPage + 1)),
              child: Text(s.t('next')),
            ),
          ],
        ),
        const SizedBox(height: 96),
      ],
    ),
  );
  Widget loginView() => Center(
    child: SingleChildScrollView(
      padding: const EdgeInsets.all(24),
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 440),
        child: Form(
          key: loginForm,
          child: AutofillGroup(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  s.t('tagline'),
                  style: Theme.of(context).textTheme.headlineLarge,
                ),
                const SizedBox(height: 24),
                if (registering)
                  TextFormField(
                    key: const Key('auth-name'),
                    controller: name,
                    decoration: InputDecoration(labelText: s.t('name')),
                    enabled: !busy,
                    validator: (v) =>
                        v!.trim().isEmpty ? s.t('required') : null,
                  ),
                const SizedBox(height: 12),
                TextFormField(
                  key: const Key('auth-email'),
                  controller: email,
                  decoration: InputDecoration(labelText: s.t('email')),
                  enabled: !busy,
                  keyboardType: TextInputType.emailAddress,
                  autofillHints: const [AutofillHints.email],
                  validator: (v) =>
                      !RegExp(r'^\S+@\S+\.\S+$').hasMatch(v!.trim())
                      ? s.t('invalidEmail')
                      : null,
                ),
                const SizedBox(height: 12),
                TextFormField(
                  key: const Key('auth-password'),
                  controller: password,
                  decoration: InputDecoration(labelText: s.t('password'),
                    suffixIcon: registering ? null : IconButton(
                      key: const Key('auth-second-factor'), tooltip: s.t('authenticatorCode'),
                      icon: const Icon(Icons.shield_outlined),
                      onPressed: busy || api == null ? null : () async {
                        final boundApi = api!, fence = api!.sessionFence();
                        final value = await entry(s.t('authenticatorCode'), {'second_factor_code': ''});
                        if (!mounted || busy || registering || !identical(api, boundApi) || !fence() || value == null) return;
                        secondFactorCode.text = vendorDigits('${value['second_factor_code']}').trim();
                        setState(() => message = 'factorSupplied');
                      },
                    )),
                  enabled: !busy,
                  obscureText: true,
                  autofillHints: const [AutofillHints.password],
                  validator: (v) => v!.isEmpty
                      ? s.t('required')
                      : registering && v.length < 12
                      ? s.t('passwordLength')
                      : null,
                  onFieldSubmitted: (_) => login(),
                ),
                const SizedBox(height: 24),
                CheckboxListTile(
                  key: const Key('keep-signed-in'),
                  contentPadding: EdgeInsets.zero,
                  title: Text(s.t('keepSignedIn')),
                  subtitle: api?.canRemember == true
                      ? null
                      : Text(s.t('secureConnectionOnly')),
                  value: keepSignedIn,
                  onChanged: busy || api?.canRemember != true
                      ? null
                      : (value) => setState(() => keepSignedIn = value!),
                ),
                if (restoreFailed)
                  TextButton(
                    onPressed: busy ? null : restoreSaved,
                    child: Text(s.t('retrySignIn')),
                  ),
                FilledButton(
                  key: const Key('auth-submit'),
                  onPressed: busy || api == null ? null : login,
                  child: Text(s.t(registering ? 'register' : 'signIn')),
                ),
                TextButton(
                  onPressed: busy
                      ? null
                      : () => setState(() => registering = !registering),
                  child: Text(
                    s.t(registering ? 'alreadyAccount' : 'createAccount'),
                  ),
                ),
                TextButton(
                  onPressed: busy || api == null ? null : recovery,
                  child: Text(s.t('forgot')),
                ),
              ],
            ),
          ),
        ),
      ),
    ),
  );
  void settings() => showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    builder: (context) => SafeArea(
      child: AnimatedBuilder(
        animation: widget.preferences,
        builder: (context, _) {
          final t = EvStrings.of(context);
          final p = widget.preferences;
          return SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  t.t('settings'),
                  style: Theme.of(context).textTheme.headlineSmall,
                ),
                const SizedBox(height: 20),
                DropdownButtonFormField<ThemeMode>(
                  key: ValueKey('theme-choice-${p.theme.name}-${p.saving}'),
                  initialValue: p.theme,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: t.t('appearance')),
                  items: ThemeMode.values
                      .map(
                        (m) => DropdownMenuItem(
                          value: m,
                          child: Text(t.t(m.name)),
                        ),
                      )
                      .toList(),
                  onChanged: p.saving ? null : (v) => p.update(theme: v!),
                ),
                const SizedBox(height: 16),
                DropdownButtonFormField<Locale>(
                  key: ValueKey(
                    'language-choice-${p.locale.languageCode}-${p.supportedLocales.length}-${p.saving}',
                  ),
                  initialValue: p.locale,
                  isExpanded: true,
                  decoration: InputDecoration(labelText: t.t('language')),
                  items: [
                    for (final locale in p.supportedLocales)
                      DropdownMenuItem(
                        value: locale,
                        child: Text(t.t(locale.languageCode == 'ar' ? 'arabic' : 'english')),
                      ),
                  ],
                  onChanged: p.saving || p.supportedLocales.length == 1
                      ? null : (v) => p.update(locale: v!),
                ),
                if (p.storageError)
                  Padding(
                    padding: const EdgeInsets.all(12),
                    child: Text(t.t('storageError')),
                  ),
                const SizedBox(height: 16),
                TextButton(
                  onPressed: () => showLicensePage(
                    context: context,
                    applicationName: 'Crea-Biz EV',
                  ),
                  child: Text(t.t('licenses')),
                ),
                TextButton(
                  onPressed: () => Navigator.pop(context),
                  child: Text(t.t('close')),
                ),
              ],
            ),
          );
        },
      ),
    ),
  );
  @override
  Widget build(BuildContext context) {
    final signedIn = account != null;
    final destinations = [
      NavigationDestination(
        icon: const Icon(Icons.ev_station_outlined),
        label: s.t('discover'),
      ),
      NavigationDestination(
        icon: const Icon(Icons.event_outlined),
        label: s.t('bookings'),
      ),
      NavigationDestination(
        icon: const Icon(Icons.bolt),
        label: s.t('sessions'),
      ),
      NavigationDestination(
        icon: const Icon(Icons.directions_car_outlined),
        label: s.t('garage'),
      ),
      NavigationDestination(
        icon: const Icon(Icons.support_agent),
        label: s.t('support'),
      ),
      NavigationDestination(
        icon: const Icon(Icons.groups_outlined),
        label: s.t('fleet'),
      ),
    ];
    void select(int value) {
      _recordRequestGeneration++;
      setState(() {
        tab = value;
        records = [];
        recordPage = recordLast = 1;
        recordTotal = 0;
        error = null;
        message = null;
      });
      perform(load);
    }

    Widget content = signedIn
        ? IndexedStack(
            index: tab == 0 ? 0 : 1,
            children: [
              CatalogView(
                key: catalogKey,
                discoveryApi: api,
                onChooseConnectors: chooseConnectors,
                onFavorite: (station, desired) =>
                    api!.setFavorite(station.id, desired),
                onExpired: expiredSession,
                onFavorites: () async {
                  await Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (routeContext) => Scaffold(
                        appBar: AppBar(
                          title: Text(
                            EvStrings.of(routeContext).t('savedStations'),
                          ),
                        ),
                        body: CatalogView(
                          discoveryApi: api,
                          savedOnly: true,
                          loader: (_, page) => api!.favorites(page: page),
                          customer: true,
                          onExpired: expiredSession,
                          onFavorite: (station, desired) =>
                              api!.setFavorite(station.id, desired),
                          onChooseConnectors: (station) {
                            Navigator.of(routeContext).pop();
                            chooseConnectors(station);
                          },
                          onReserve: (station) async {
                            Navigator.of(routeContext).pop();
                            await reserve(station);
                          },
                        ),
                      ),
                    ),
                  );
                  if (mounted && account?.role == 'customer')
                    await catalogKey.currentState?.refresh();
                },
                onUnified: () => Navigator.of(context).push(MaterialPageRoute<void>(builder:(unifiedContext)=>UnifiedDiscoveryView(api:api!,customer:account?.role=='customer',onCatalog:(station){
                  Navigator.of(unifiedContext).push(MaterialPageRoute<void>(builder:(detailContext)=>Scaffold(appBar:AppBar(title:Text(station.name)),body:CatalogView(
                    discoveryApi:api,customer:account?.role=='customer',
                    loader:(_,page)async=>ApiPage.fromJson(await api!.request('stations',query:{'station_id':'${station.id}','page':'$page'}),Station.fromJson),
                    onChooseConnectors:chooseConnectors,onReserve:reserve,
                  ))));
                }))),
                onRoaming: () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => RoamingView(
                      api: account?.role == 'customer' ? api : null,
                      accountId: account?.id,
                      onExpired: expiredSession,
                      queryLoader: (filters, page) async {
                        final data = await api!.request(
                          'roaming/locations',
                          query: {...filters, 'page': '$page'},
                        );
                        return ApiPage.fromJson(data, RoamingLocation.fromJson);
                      },
                      loader: (page) async {
                        final data = await api!.request(
                          'roaming/locations',
                          query: {'page': '$page'},
                        );
                        return ApiPage.fromJson(data, RoamingLocation.fromJson);
                      },
                    ),
                  ),
                ),
                loader: (filter, page) => api!.catalog(
                  filter: filter,
                  page: page,
                  includeFavorites: account?.role == 'customer',
                ),
                customer: account!.role == 'customer',
                busy: busy,
                onReserve: reserve,
              ),
              tab == 4
                  ? SupportView(
                      key: supportKey,
                      api: api!,
                      accountId: account!.id,
                      onSessionExpired: expiredSession,
                      onBatteryDiscovery: discoverBatteryVehicle,
                    )
                  : tab == 5
                  ? FleetView(
                      api: api!,
                      accountId: account!.id,
                      onExpired: expiredSession,
                    )
                  : tab == 2
                  ? SessionsView(
                      api: api!,
                      role: account!.role,
                      onExpired: expiredSession,
                    )
                  : recordsView(),
            ],
          )
        : restoring
        ? Center(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                const CircularProgressIndicator(),
                Text(s.t('restoringSession')),
              ],
            ),
          )
        : loginView();
    final wide = MediaQuery.sizeOf(context).width >= 800;
    return Scaffold(
      appBar: AppBar(
        title: Text(
          signedIn ? '${s.t('brand')} · ${s.t(account!.role)}' : s.t('brand'),
        ),
        actions: [
          IconButton(
            key: const Key('settings'),
            tooltip: s.t('settings'),
            onPressed: settings,
            icon: const Icon(Icons.tune),
          ),
          if (signedIn)
            PopupMenuButton<String>(
              tooltip: s.t('account'),
              onSelected: (value) async {
                if (value == 'accountSecondFactor') {
                  await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => AccountSecondFactorView(api: api!, onExpired: expiredSession)));
                } else if (value == 'phoneVerification') {
                  await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => PhoneVerificationView(api: api!, onExpired: expiredSession)));
                } else if (value == 'revokeSessions') {
                  await revokeSessions();
                } else if (value == 'profile') {
                  profile();
                } else if (value == 'privacyRequests') {
                  final privacyApi = api;
                  final owner = account;
                  if (privacyApi == null || owner == null) return;
                  final session = privacyApi.sessionFence();
                  await Navigator.of(context).push(MaterialPageRoute<void>(
                    builder: (_) {
                      if (!session()) return Scaffold(appBar: AppBar());
                      return PrivacyRequestsView(
                        api: privacyApi,
                        ownerId: owner.id,
                        onExpired: expiredSession,
                      );
                    },
                  ));
                } else if (value == 'ocpiOperations') {
                  await Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => OcpiOperationsView(
                        api: api!,
                        admin: account?.role == 'admin',
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'vehicleModelCatalog') {
                  await Navigator.of(context).push(MaterialPageRoute<void>(
                    builder: (_) => AdminVehicleModelCatalogView(
                      api: api!, onExpired: expiredSession,
                    ),
                  ));
                } else if (value == 'licensedDiscovery') {
                  await Navigator.of(context).push(MaterialPageRoute<void>(
                    builder: (_) => LicensedDiscoveryScreen(api: api!, onExpired: expiredSession),
                  ));
                } else if (value == 'inventory') {
                  await Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => VendorInventoryView(
                        api: api!,
                        metadataEditor: account?.role == 'vendor',
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                  if (mounted && account != null)
                    await perform(() async {
                      final current = await api!.request('me');
                      if (mounted)
                        setState(
                          () => account = Account.fromJson(
                            Map<String, dynamic>.from(current as Map),
                          ),
                        );
                    });
                } else if (value == 'tariffs') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => TariffWorkspaceView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'hostedPayments') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => HostedCheckoutView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'financeApprovalQueue' && account?.role == 'admin') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => FinanceApprovalQueueView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'financialAnalytics') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => FinancialAnalyticsView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'riderAccess') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) =>
                          RiderAccessView(api: api!, onExpired: expiredSession),
                    ),
                  );
                } else if (value == 'adminCampaignReview') {
                  if (account?.role != 'admin') return;
                  Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) =>
                    AdminCampaignReviewView(api: api!, onExpired: expiredSession)));
                } else if (value == 'vendorCampaigns') {
                  Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) =>
                    VendorCampaignsView(api: api!, onExpired: expiredSession)));
                } else if (value == 'providerDisputes') {
                  Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) =>
                    ProviderDisputesView(api: api!, onExpired: expiredSession)));
                } else if (value == 'paymentCases') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => PaymentCasesView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'subscriptions') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => SubscriptionsView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'recurringPayments') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => RecurringPaymentsView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'subscriptionNotices') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => PaymentRecoveryView(
                        api: api!,
                        onExpired: expiredSession,
                        subscriptionNotices: true,
                      ),
                    ),
                  );
                } else if (value == 'paymentRecovery') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => PaymentRecoveryView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'corporateBilling') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => CorporateBillingView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'vendorFinance') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => VendorFinanceView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'refundRequests') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => RefundRequestsView(
                        api: api!,
                        onExpired: expiredSession,
                        role: account!.role,
                      ),
                    ),
                  );
                } else if (value == 'financialDocuments') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => FinancialDocumentsView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'referrals' &&
                    account?.role == 'customer') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => ReferralView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'partnerRewards' &&
                    account?.role == 'customer') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => PartnerRewardsView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'loyalty') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) =>
                          LoyaltyView(api: api!, onExpired: expiredSession),
                    ),
                  );
                } else if (value == 'invoices') {
                  Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) => InvoiceHistoryView(
                        api: api!,
                        onExpired: expiredSession,
                      ),
                    ),
                  );
                } else if (value == 'verify') {
                  final requestApi = api!;
                  final owner = account!;
                  final generation = _performGeneration;
                  final session = requestApi.sessionFence();
                  bool current() =>
                      mounted &&
                      generation == _performGeneration &&
                      identical(api, requestApi) &&
                      session() &&
                      account?.id == owner.id &&
                      account?.role == owner.role;
                  perform(() async {
                    await requestApi.request(
                      'email/verification-notification',
                      method: 'POST',
                    );
                    if (!current()) return;
                    final updated = await requestApi.request('me');
                    if (!current()) return;
                    setState(() {
                      account = Account.fromJson(
                        Map<String, dynamic>.from(updated as Map),
                      );
                      message = account!.emailVerified
                          ? 'emailVerified'
                          : 'verificationRequested';
                    });
                  });
                } else if (value == 'forget') {
                  final requestApi = api!;
                  final owner = account!;
                  final generation = _performGeneration;
                  perform(() async {
                    await requestApi.forgetSession();
                    // Forget rotates the API epoch by design. The account
                    // generation and identity, not the pre-call epoch, fence
                    // the completion against a newer login.
                    if (!mounted ||
                        generation != _performGeneration ||
                        !identical(api, requestApi) ||
                        account?.id != owner.id ||
                        account?.role != owner.role) return;
                    setState(() {
                      keepSignedIn = false;
                      message = 'sessionForgotten';
                    });
                  });
                } else {
                  final requestApi = api!;
                  final owner = account!;
                  final generation = _performGeneration;
                  perform(() async {
                    try {
                      await requestApi.signOut();
                    } finally {
                      // An old sign-out can finish after a new user logs in.
                      // Never clear the newer account's authenticated view.
                      if (mounted &&
                          generation == _performGeneration &&
                          identical(api, requestApi) &&
                          account?.id == owner.id &&
                          account?.role == owner.role &&
                          !requestApi.remembered) resetSession();
                    }
                  });
                }
              },
              itemBuilder: (_) => [
                if (['customer', 'vendor'].contains(account?.role))
                  PopupMenuItem(
                    value: 'licensedDiscovery', enabled: !busy,
                    child: Text(s.arabic ? 'اكتشاف الشحن من مصدر مرخص' : 'Licensed charging discovery'),
                  ),
                if (account!.role == 'admin')
                  PopupMenuItem(
                    value: 'vehicleModelCatalog',
                    enabled: !busy,
                    child: Text(modelText(context, 'Curated vehicle catalog', 'كتالوج المركبات المنسق')),
                  ),
                PopupMenuItem(
                  value: 'inventory',
                  enabled: !busy,
                  child: Text(inventoryText(context, 'companies')),
                ),
                if (account!.role == 'vendor')
                  PopupMenuItem(
                    value: 'tariffs',
                    enabled: !busy,
                    child: Text(s.t('pricing')),
                  ),
                PopupMenuItem(
                  value: 'hostedPayments',
                  enabled: !busy,
                  child: Text(hostedText(context, 'history')),
                ),
                PopupMenuItem(
                  value: 'financialAnalytics',
                  enabled: !busy,
                  child: Text(analyticsText(context, 'title')),
                ),
                if (account!.role == 'admin')
                  PopupMenuItem(
                    value: 'financeApprovalQueue',
                    enabled: !busy,
                    child: Text(financeReviewText(context, 'Pending finance reviews', 'المراجعات المالية المعلقة')),
                  ),
                if (account!.role == 'admin')
                  PopupMenuItem(
                    value: 'adminCampaignReview',
                    enabled: !busy,
                    child: Text(Localizations.localeOf(context).languageCode == 'ar' ? 'إدارة الحملات' : 'Campaign administration'),
                  ),
                if (account!.role == 'vendor')
                  PopupMenuItem(
                    value: 'vendorCampaigns',
                    enabled: !busy,
                    child: Text(Localizations.localeOf(context).languageCode == 'ar' ? 'حملات المورّد' : 'Vendor campaigns'),
                  ),
                if (['customer', 'vendor'].contains(account!.role))
                  PopupMenuItem(
                  value: 'providerDisputes',
                  enabled: !busy,
                  child: Text(providerDisputeText(context, 'Provider disputes', 'نزاعات مزود الدفع')),
                ),
                PopupMenuItem(
                  value: 'paymentCases',
                  enabled: !busy,
                  child: Text(caseText(context, 'title')),
                ),
                PopupMenuItem(
                  value: 'subscriptions',
                  enabled: !busy,
                  child: Text(subscriptionText(context, 'title')),
                ),
                PopupMenuItem(
                  value: 'recurringPayments',
                  enabled: !busy,
                  child: Text(
                    Localizations.localeOf(context).languageCode == 'ar'
                        ? recurringAr['title']!
                        : recurringEn['title']!,
                  ),
                ),
                PopupMenuItem(
                  value: 'subscriptionNotices',
                  enabled: !busy,
                  child: Text(recoveryText(context, 'notices')),
                ),
                PopupMenuItem(
                  value: 'paymentRecovery',
                  enabled: !busy,
                  child: Text(recoveryText(context, 'title')),
                ),
                PopupMenuItem(
                  value: 'invoices',
                  enabled: !busy,
                  child: Text(s.t('invoiceHistory')),
                ),
                PopupMenuItem(
                  value: 'corporateBilling',
                  enabled: !busy,
                  child: Text(corporateText(context, 'title')),
                ),
                if (account!.role == 'vendor')
                  PopupMenuItem(
                    value: 'vendorFinance',
                    enabled: !busy,
                    child: Text(vendorFinanceText(context, 'title')),
                  ),
                PopupMenuItem(
                  value: 'refundRequests',
                  enabled: !busy,
                  child: Text(refundText(context, 'title')),
                ),
                PopupMenuItem(
                  value: 'financialDocuments',
                  enabled: !busy,
                  child: Text(financialText(context, 'title')),
                ),
                PopupMenuItem(
                  value: 'loyalty',
                  enabled: !busy,
                  child: Text(loyaltyText(context, 'title')),
                ),
                if (account?.role == 'customer')
                  PopupMenuItem(
                    value: 'partnerRewards',
                    enabled: !busy,
                    child: Text(partnerRewardsTitle(context)),
                  ),
                if (account?.role == 'customer')
                  PopupMenuItem(
                    value: 'referrals',
                    enabled: !busy,
                    child: Text(referralTitle(context)),
                  ),
                if (['vendor', 'admin'].contains(account?.role))
                  PopupMenuItem(
                    value: 'ocpiOperations',
                    enabled: !busy,
                    child: Text(partnerOperationsTitle(context)),
                  ),
                if (account?.role == 'customer')
                  PopupMenuItem(
                    value: 'riderAccess',
                    enabled: !busy,
                    child: Text(riderTitle(context)),
                  ),
                PopupMenuItem(
                  value: 'privacyRequests', enabled: !busy,
                  child: Text(Localizations.localeOf(context).languageCode == 'ar'
                      ? 'طلبات الخصوصية والبيانات' : 'Privacy and data requests'),
                ),
                PopupMenuItem(
                  value: 'profile',
                  enabled: !busy,
                  child: Text(s.t('profile')),
                ),
                PopupMenuItem(
                  value: 'verify',
                  enabled: !busy && !account!.emailVerified,
                  child: Text(
                    s.t(
                      account!.emailVerified ? 'emailVerified' : 'verifyEmail',
                    ),
                  ),
                ),
                if (api!.remembered)
                  PopupMenuItem(
                    value: 'forget',
                    enabled: !busy,
                    child: Text(s.t('forgetSignIn')),
                  ),
                PopupMenuItem(
                  value: 'accountSecondFactor',
                  enabled: !busy,
                  child: Text(s.t('authenticatorSettings')),
                ),
                PopupMenuItem(
                  value: 'phoneVerification',
                  enabled: !busy,
                  child: Text(Localizations.localeOf(context).languageCode == 'ar' ? 'التحقق من رقم الهاتف' : 'Verify your phone'),
                ),
                PopupMenuItem(
                  value: 'revokeSessions',
                  enabled: !busy,
                  child: Text(s.t('signOutEverywhere')),
                ),
                PopupMenuItem(
                  value: 'logout',
                  enabled: !busy,
                  child: Text(s.t('signOut')),
                ),
              ],
            ),
        ],
      ),
      body: SafeArea(
        child: Column(
          children: [
            if (busy) const LinearProgressIndicator(),
            if (error != null ||
                message != null ||
                widget.preferences.storageError)
              Padding(
                padding: const EdgeInsets.all(12),
                child: Semantics(
                  liveRegion: true,
                  child: Text(
                    s.t(error ?? message ?? 'storageError'),
                    style: TextStyle(
                      color: error != null
                          ? Theme.of(context).colorScheme.error
                          : null,
                    ),
                  ),
                ),
              ),
            Expanded(
              child: wide && signedIn
                  ? Row(
                      children: [
                        NavigationRail(
                          selectedIndex: tab,
                          onDestinationSelected: busy ? null : select,
                          labelType: NavigationRailLabelType.all,
                          destinations: destinations
                              .map(
                                (d) => NavigationRailDestination(
                                  icon: d.icon,
                                  label: Text(d.label),
                                ),
                              )
                              .toList(),
                        ),
                        const VerticalDivider(width: 1),
                        Expanded(child: content),
                      ],
                    )
                  : content,
            ),
          ],
        ),
      ),
      floatingActionButton:
          signedIn &&
              ((tab == 0 && account?.role == 'vendor') || tab == 3 || tab == 4)
          ? FloatingActionButton(
              tooltip: s.t('create'),
              onPressed: busy ? null : create,
              child: const Icon(Icons.add),
            )
          : null,
      bottomNavigationBar: signedIn && !wide
          ? NavigationBar(
              selectedIndex: tab,
              labelBehavior:
                  NavigationDestinationLabelBehavior.onlyShowSelected,
              onDestinationSelected: busy ? null : select,
              destinations: destinations,
            )
          : null,
    );
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed) {
      _reservationLifecycleGeneration++;
      if (tab == 1) _recordRequestGeneration++;
      _bookingConsent = null; // Old confirmation never survives background/resume.
      secondFactorCode.clear();
      password.clear();
    } else {
      _refreshLanguages();
      if (mounted) setState(() {});
      _onNavigationAvailable();
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    NativeNavigationBridge.pending.removeListener(_onNavigationAvailable);
    secondFactorCode.dispose();
    email.dispose();
    password.dispose();
    name.dispose();
    if (widget.initialApi == null) api?.close();
    super.dispose();
  }
}

class EntryDialog extends StatefulWidget {
  final String title;
  final Map<String, String> fields;
  const EntryDialog({super.key, required this.title, required this.fields});
  @override
  State<EntryDialog> createState() => _EntryDialogState();
}

class _EntryDialogState extends State<EntryDialog> with WidgetsBindingObserver {
  late final Map<String, TextEditingController> controls;
  final form = GlobalKey<FormState>();
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    controls = widget.fields.map(
      (k, v) => MapEntry(k, TextEditingController(text: v)),
    );
  }

  @override
  Widget build(BuildContext context) {
    final s = EvStrings.of(context);
    return AlertDialog(
      title: Text(widget.title),
      content: SizedBox(
        width: 420,
        child: SingleChildScrollView(
          child: Form(
            key: form,
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: controls.entries
                  .map(
                    (e) => Padding(
                      padding: const EdgeInsets.only(bottom: 12),
                      child: ['source', 'connector_type'].contains(e.key)
                          ? DropdownButtonFormField<String>(
                              initialValue: e.value.text,
                              isExpanded: true,
                              decoration: InputDecoration(
                                labelText: s.t(e.key),
                              ),
                              items:
                                  (e.key == 'source'
                                          ? ['simulator', 'discovery']
                                          : ['CCS2', 'Type2', 'CHAdeMO'])
                                      .map(
                                        (v) => DropdownMenuItem(
                                          value: v,
                                          child: Text(
                                            v == 'simulator'
                                                ? s.t('simulated')
                                                : v == 'discovery'
                                                ? s.t('discoveryOnly')
                                                : v,
                                          ),
                                        ),
                                      )
                                      .toList(),
                              onChanged: (v) => e.value.text = v!,
                            )
                          : TextFormField(
                              controller: e.value,
                              obscureText: ['password', 'second_factor_code'].contains(e.key),
                              autocorrect: !['password', 'second_factor_code'].contains(e.key),
                              enableSuggestions: !['password', 'second_factor_code'].contains(e.key),
                              maxLength: ['password', 'second_factor_code'].contains(e.key) ? 128 : null,
                              decoration: InputDecoration(
                                labelText: s.t(e.key),
                              ),
                              minLines: e.key == 'body' ? 3 : 1,
                              maxLines: e.key == 'body' ? 6 : 1,
                              validator: (v) =>
                                  v!.trim().isEmpty ? s.t('required') : null,
                            ),
                    ),
                  )
                  .toList(),
            ),
          ),
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: Text(s.t('cancel')),
        ),
        FilledButton(
          onPressed: () {
            if (form.currentState!.validate())
              Navigator.pop(
                context,
                controls.map((k, v) => MapEntry(k, k == 'password' ? v.text : v.text.trim())),
              );
          },
          child: Text(s.t('save')),
        ),
      ],
    );
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed) {
      controls['password']?.clear(); controls['second_factor_code']?.clear();
    }
  }
  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    for (final c in controls.values) c.dispose();
    super.dispose();
  }
}
