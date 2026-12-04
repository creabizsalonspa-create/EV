import 'dart:async';
import 'dart:math';
import 'package:flutter/material.dart';
import 'api.dart';
import 'money_input.dart';
import 'strings.dart';

/// Native vendor pricing and explicitly enabled Admin TEST schedule review.
class TariffWorkspaceView extends StatefulWidget {
  final EvApi api;
  final VoidCallback onExpired;
  final Map<String, dynamic>? station;
  final bool admin;
  const TariffWorkspaceView({
    super.key,
    required this.api,
    required this.onExpired,
    this.station,
    this.admin = false,
  });
  @override
  State<TariffWorkspaceView> createState() => _TariffWorkspaceViewState();
}

class _TariffWorkspaceViewState extends State<TariffWorkspaceView> with WidgetsBindingObserver {
  final form = GlobalKey<FormState>();
  final price = TextEditingController(), tax = TextEditingController();
  ApiPage<Map<String, dynamic>>? data;
  Map<String, dynamic>? pricingContext, effectiveTariff;
  String? tariffAsOf;
  bool compatible = false, scheduleAvailable = false;
  bool busy = false, uncertain = false;
  Object? error;
  int generation = 0, target = 1;
  late String key;
  late bool Function() accountFence;
  StreamSubscription<int>? subscription;
  final scheduleInvalidations = StreamController<int>.broadcast();
  bool foreground = true;
  bool get active => mounted && foreground && accountFence();
  bool current(int epoch, EvApi source) =>
      active && epoch == generation && identical(source, widget.api);
  void redact() {
    generation++;
    scheduleInvalidations.add(generation);
    data = null;
    pricingContext = effectiveTariff = null;
    tariffAsOf = null;
    price.clear();
    tax.clear();
    busy = compatible = uncertain = scheduleAvailable = false;
    target = 1;
    error = null;
  }
  void subscribe() {
    final source = widget.api;
    subscription = source.sessionEvents.listen((_) {
      if (mounted && identical(source, widget.api) && !accountFence()) {
        setState(redact);
      }
    });
  }
  VoidCallback guard(VoidCallback action) {
    final epoch = generation, source = widget.api;
    return () { if (current(epoch, source) && !busy) action(); };
  }
  @override
  void initState() {
    super.initState();
    accountFence = widget.api.sessionFence();
    final state = WidgetsBinding.instance.lifecycleState;
    foreground = state == null || state == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    subscribe();
    renewKey();
    if (active) load();
  }

  @override
  void didUpdateWidget(covariant TariffWorkspaceView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.api, widget.api)) {
      unawaited(subscription?.cancel());
      redact();
      accountFence = widget.api.sessionFence();
      subscribe();
      if (active) load();
    } else if (!accountFence()) {
      redact();
    } else if (oldWidget.station?['id'] != widget.station?['id'] ||
        oldWidget.station?['currency'] != widget.station?['currency'] ||
        oldWidget.station?['minor_units'] != widget.station?['minor_units'] ||
        oldWidget.admin != widget.admin) {
      redact();
      if (active) load();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final resumed = state == AppLifecycleState.resumed;
    if (!mounted || resumed == foreground) return;
    setState(() { foreground = resumed; redact(); });
    // Refresh explicitly; never replay an unacknowledged price publication.
  }

  void renewKey() {
    final random = Random.secure();
    key = List.generate(
      16,
      (_) => random.nextInt(256).toRadixString(16).padLeft(2, '0'),
    ).join();
  }

  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    unawaited(subscription?.cancel());
    scheduleInvalidations.add(generation);
    unawaited(scheduleInvalidations.close());
    price.dispose();
    tax.dispose();
    super.dispose();
  }

  Future<void> load({int page = 1, bool afterPublish = false}) async {
    if (!active || (busy && !afterPublish)) return;
    final epoch = ++generation, source = widget.api;
    scheduleInvalidations.add(epoch);
    target = page;
    setState(() {
      busy = true;
      error = null;
      data = null;
      pricingContext = null;
      effectiveTariff = null;
      tariffAsOf = null;
      compatible = scheduleAvailable = false;
      price.clear();
      tax.clear();
    });
    try {
      final response = await source.request(
        widget.station == null
            ? 'finance/stations'
            : 'stations/${widget.station!['id']}/tariffs',
        query: {'page': '$page'},
      );
      final result = ApiPage.fromJson(response, (row) => row);
      if (widget.station != null &&
          response['pricing_context']?['evidence'] != 'SIMULATED')
        throw const ApiException(409, 'Unsupported pricing evidence.');
      if (widget.station == null &&
          result.items.any((row) => row['evidence'] != 'SIMULATED'))
        throw const ApiException(409, 'Unsupported pricing evidence.');
      Map<String, dynamic>? effective;
      bool matches = false;
      if (widget.station != null) {
        final raw = response['active_tariff'];
        final ctx = response['pricing_context'];
        matches = response['active_tariff_context_matches'] == true;
        bool bounded(dynamic v, int max) => v is int && v >= 0 && v <= max;
        if (!response.containsKey('active_tariff') ||
            response['active_tariff_context_matches'] is! bool ||
            response['tariff_as_of'] is! String ||
            DateTime.tryParse(response['tariff_as_of'] as String) == null ||
            (raw == null && matches) ||
            (raw != null && (raw is! Map ||
                !bounded(raw['id'], 9007199254740991) || raw['id'] == 0 ||
                raw['station_id'] != widget.station!['id'] ||
                !bounded(raw['rate_minor_per_kwh'], 1000000) ||
                !bounded(raw['tax_bps'], 10000) || !bounded(raw['commission_bps'], 10000) ||
                (matches && (raw['currency'] != ctx['currency'] ||
                    raw['minor_units'] != ctx['minor_units']))))) {
          throw const FormatException('Invalid effective tariff authority.');
        }
        if (raw != null) {
          effective = Map<String, dynamic>.from(raw as Map);
          for (final row in result.items.where((r) => r['id'] == effective!['id'])) {
            for (final field in ['station_id', 'rate_minor_per_kwh', 'tax_bps',
              'commission_bps', 'currency', 'minor_units', 'effective_from']) {
              if (row[field] != effective[field]) {
                throw const FormatException('Conflicting effective tariff history.');
              }
            }
          }
        }
      }
      if (current(epoch, source))
        setState(() {
          data = result;
          uncertain = false;
          renewKey();
          if (widget.station != null)
            pricingContext = Map<String, dynamic>.from(
              response['pricing_context'] as Map,
            );
          if (widget.station != null) {
            effectiveTariff = effective;
            tariffAsOf = response['tariff_as_of'] as String;
            compatible = effective == null || matches;
            scheduleAvailable = widget.admin && response['schedule_review_available'] == true;
          }
          if (widget.station != null && page == 1 && compatible) {
            final latest = effective;
            price.text = latest == null
                ? ''
                : minorDecimal(
                    latest['rate_minor_per_kwh'] as int,
                    latest['minor_units'] as int,
                  );
            tax.text = latest == null
                ? ''
                : minorDecimal(latest['tax_bps'] as int, 2);
          }
        });
    } catch (e) {
      if (current(epoch, source)) {
        if (e is ApiException && [401, 419].contains(e.status)) {
          widget.onExpired();
          return;
        }
        setState(() => error = e);
      }
    } finally {
      if (current(epoch, source)) setState(() => busy = false);
    }
  }

  Future<void> publish() async {
    if (!active || widget.admin || !compatible || busy || uncertain || form.currentState?.validate() != true) return;
    final epoch = ++generation, station = widget.station!, source = widget.api;
    final body = {
      'rate_minor_per_kwh': decimalMinor(
        price.text,
        pricingContext!['minor_units'] as int,
      ),
      'tax_bps': decimalMinor(tax.text, 2, maximum: 10000),
      'commission_bps': 0,
      'idempotency_key': key,
      'expected_minor_units': pricingContext!['minor_units'],
      'expected_currency': pricingContext!['currency'],
      'expected_active_tariff_id': effectiveTariff?['id'],
    };
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await source.request(
        'stations/${station['id']}/tariffs',
        method: 'POST',
        body: body,
      );
      if (current(epoch, source)) await load(afterPublish: true);
    } catch (e) {
      if (current(epoch, source)) {
        if (e is ApiException && [401, 419].contains(e.status)) {
          widget.onExpired();
          return;
        }
        setState(() {
          error = e;
          uncertain = !(e is ApiException && [422, 429].contains(e.status));
        });
      }
    } finally {
      if (current(epoch, source)) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = EvStrings.of(context), page = data, station = widget.station;
    final digits = pricingContext?['minor_units'];
    if (!active) return Scaffold(
      appBar: AppBar(title: Text(s.t('pricing'))),
      body: Center(child: Text(s.arabic
          ? 'أعد فتح التسعير أو حدّث عند العودة.'
          : 'Reopen pricing or refresh when active.')),
    );
    return Scaffold(
      appBar: AppBar(
        title: Text(station == null ? s.t('pricing') : '${station['name']}'),
      ),
      body: RefreshIndicator(
        onRefresh: () => load(page: target),
        child: ListView(
          padding: const EdgeInsets.all(16),
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            Text(s.t('tariffDisclaimer')),
            TextButton(
              onPressed: busy ? null : guard(() { load(page: target); }),
              child: Text(s.t('refreshPricing')),
            ),
            if (busy) const LinearProgressIndicator(),
            if (error != null)
              Text(s.t(uncertain ? 'pricingUncertain' : errorKey(error!))),
            if (error != null && !busy && !uncertain)
              TextButton(
                onPressed: guard(() { load(page: target); }),
                child: Text(s.t('retry')),
              ),
            if (page != null) ...[
              if (station != null) ...[
                Text(s.t('tariffSnapshot')),
                if (effectiveTariff != null)
                  Text('Effective pricing version / إصدار التسعير الساري #${effectiveTariff!['id']} · $tariffAsOf',
                    key: const Key('effective-tariff-version'))
                else
                  const Text('No effective pricing version / لا يوجد إصدار تسعير سارٍ'),
                if (!compatible)
                  const Text('Effective tariff denomination mismatch / اختلاف عملة أو دقة التسعير الساري'),
                if (scheduleAvailable && page.current == 1 && digits is int && digits >= 0 && digits <= 3)
                  OutlinedButton(
                    key: const Key('native-scheduled-tariff-review'),
                    onPressed: busy ? null : guard(() {
                      final source = widget.api, pricing = pricingContext!;
                      final parentFence = accountFence, expired = widget.onExpired;
                      final parentEpoch = generation;
                      final stationId = station['id'] as int, currency = pricing['currency'] as String;
                      bool origin() => mounted && foreground && widget.admin && scheduleAvailable &&
                          generation == parentEpoch && identical(widget.api, source) &&
                          widget.station?['id'] == stationId && parentFence() &&
                          pricingContext?['currency'] == currency &&
                          pricingContext?['minor_units'] == digits;
                      Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) =>
                        ScheduledTariffView(api: source, onExpired: expired,
                          stationId: stationId, currency: currency,
                          precision: digits, originalSession: origin,
                          originInvalidations: scheduleInvalidations.stream)));
                    }),
                    child: Text(s.arabic ? 'مراجعة التسعير المجدول' : 'Review scheduled pricing'),
                  ),
                if (!widget.admin && compatible && page.current == 1 &&
                    digits is int &&
                    digits >= 0 &&
                    digits <= 3)
                  Form(
                    key: form,
                    child: Column(
                      children: [
                        Text(
                          s.t('pricingMaximum', {
                            'amount': minorDecimal(1000000, digits),
                            'currency': pricingContext!['currency'],
                          }),
                        ),
                        TextFormField(
                          controller: price,
                          enabled: !busy && !uncertain,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          maxLength: 20,
                          decoration: InputDecoration(
                            labelText: s.t('pricePerKwh', {
                              'currency': pricingContext!['currency'],
                            }),
                          ),
                          validator: (v) =>
                              decimalMinor(v ?? '', digits) != null
                              ? null
                              : s.t('invalidExactPrice'),
                        ),
                        TextFormField(
                          controller: tax,
                          enabled: !busy && !uncertain,
                          keyboardType: const TextInputType.numberWithOptions(
                            decimal: true,
                          ),
                          maxLength: 20,
                          decoration: InputDecoration(
                            labelText: s.t('taxPercent'),
                          ),
                          validator: (v) =>
                              decimalMinor(v ?? '', 2, maximum: 10000) != null
                              ? null
                              : s.t('invalidExactPrice'),
                        ),
                        Text(s.t('commissionRetained')),
                        FilledButton(
                          onPressed: busy || uncertain ? null : guard(() { publish(); }),
                          child: Text(s.t('publishPricing')),
                        ),
                      ],
                    ),
                  ),
                if (digits == null) Text(s.t('pricingRegionMissing')),
                if (page.items.isEmpty) Text(s.t('noPricingVersions')),
                for (final row in page.items)
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(16),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            s.t('pricingVersion', {'id': row['id']}),
                            style: Theme.of(context).textTheme.titleMedium,
                          ),
                          Text(
                            '${minorDecimal(row['rate_minor_per_kwh'] as int, row['minor_units'] as int)} ${row['currency']} / kWh',
                          ),
                          Text(
                            s.t('pricingPercentages', {
                              'tax': minorDecimal(row['tax_bps'] as int, 2),
                              'commission': minorDecimal(
                                row['commission_bps'] as int,
                                2,
                              ),
                            }),
                          ),
                          Text('${row['effective_from']}'),
                        ],
                      ),
                    ),
                  ),
              ] else ...[
                if (page.items.isEmpty) Text(s.t('noPricingStations')),
                for (final row in page.items)
                  Card(
                    child: ListTile(
                      title: Text('${row['name']}'),
                      subtitle: Text('${row['currency']}'),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: busy ? null : guard(() { Navigator.of(context).push(
                        MaterialPageRoute<void>(
                          builder: (_) => TariffWorkspaceView(
                            api: widget.api,
                            onExpired: widget.onExpired,
                            station: row,
                            admin: widget.admin,
                          ),
                        ),
                      ); }),
                    ),
                  ),
              ],
              Text(
                s.t('page', {
                  'page': page.current,
                  'last': page.last,
                  'total': page.total,
                }),
              ),
              Wrap(
                spacing: 12,
                children: [
                  OutlinedButton(
                    onPressed: busy || page.current <= 1
                        ? null
                        : guard(() { load(page: page.current - 1); }),
                    child: Text(s.t('previous')),
                  ),
                  OutlinedButton(
                    onPressed: busy || page.current >= page.last
                        ? null
                        : guard(() { load(page: page.current + 1); }),
                    child: Text(s.t('next')),
                  ),
                ],
              ),
            ],
          ],
        ),
      ),
    );
  }
}

/// The server owns both the activation clock and the reviewed denomination.
class ScheduledTariffReview {
  final Map<String, dynamic>? active, pending;
  final DateTime clock;
  const ScheduledTariffReview(this.active, this.pending, this.clock);
  static DateTime? utcSecond(dynamic raw, {bool stored = false}) {
    if (raw is! String) return null;
    final value = stored ? raw.replaceFirst(' ', 'T') + 'Z' : raw;
    if (!RegExp(r'^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$').hasMatch(value)) return null;
    final time = DateTime.tryParse(value);
    if (time == null || time.year == 0 || time.toUtc().toIso8601String() != value.replaceFirst('Z', '.000Z')) return null;
    return time;
  }
  factory ScheduledTariffReview.parse(dynamic raw, int station, String currency, int precision) {
    Never invalid() => throw const FormatException('Invalid schedule evidence.');
    if (raw is! Map || raw['evidence'] != 'SIMULATED' ||
        raw['physical_availability_verified'] != false ||
        raw['pricing_context'] is! Map ||
        raw['pricing_context']['currency'] != currency ||
        raw['pricing_context']['minor_units'] != precision ||
        precision < 0 || precision > 3 ||
        !RegExp(r'^[A-Z]{3}$').hasMatch(currency)) invalid();
    final serverTime = raw['server_time'];
    final clock = utcSecond(serverTime is String && serverTime.endsWith('+00:00')
        ? serverTime.substring(0, serverTime.length - 6) + 'Z' : serverTime);
    if (clock == null) invalid();
    Map<String, dynamic>? row(String kind) {
      final key = '${kind}_tariff', matches = raw['${kind}_tariff_context_matches'];
      if (!raw.containsKey(key) || matches is! bool) invalid();
      final value = raw[key];
      if (value == null) {
        if (matches) invalid();
        return null;
      }
      bool bounded(dynamic n, int max) => n is int && n >= 0 && n <= max;
      if (value is! Map || !bounded(value['id'], 9007199254740991) ||
          value['id'] == 0 || value['station_id'] != station ||
          !bounded(value['minor_units'], 3) || value['currency'] is! String ||
          !RegExp(r'^[A-Z]{3}$').hasMatch(value['currency'] as String) ||
          !bounded(value['rate_minor_per_kwh'], 1000000) ||
          !bounded(value['tax_bps'], 10000) || !bounded(value['commission_bps'], 10000)) invalid();
      final at = utcSecond(value['effective_from'], stored: true);
      if (at == null || at.isAfter(clock) != (kind == 'pending') ||
          matches != (value['currency'] == currency && value['minor_units'] == precision)) invalid();
      return Map<String, dynamic>.unmodifiable(Map<String, dynamic>.from(value));
    }
    return ScheduledTariffReview(row('active'), row('pending'), clock);
  }
}

/// Admin scheduling remains feature-gated by the API; no payment authority.
class ScheduledTariffView extends StatefulWidget {
  final EvApi api;
  final VoidCallback onExpired;
  final int stationId, precision;
  final String currency;
  final bool Function()? originalSession;
  final Stream<int>? originInvalidations;
  const ScheduledTariffView({super.key, required this.api, required this.onExpired,
    required this.stationId, required this.currency, required this.precision,
    this.originalSession, this.originInvalidations});
  @override
  State<ScheduledTariffView> createState() => _ScheduledTariffViewState();
}
class _ScheduledTariffViewState extends State<ScheduledTariffView> with WidgetsBindingObserver {
  final at = TextEditingController(), price = TextEditingController(),
      tax = TextEditingController(), commission = TextEditingController();
  late final bool Function() fence;
  late final EvApi boundApi;
  bool retired = false;
  StreamSubscription<int>? session, originEvents;
  ScheduledTariffReview? review;
  bool foreground = true, busy = false, uncertain = false;
  String? notice;
  int generation = 0;
  bool get active => mounted && foreground && !retired && identical(boundApi, widget.api) && fence();
  bool current(int epoch) => active && epoch == generation;
  String get path => 'stations/${widget.stationId}/tariffs/schedule';
  void clear() {
    generation++;
    review = null;
    for (final controller in [at, price, tax, commission]) { controller.clear(); }
    busy = uncertain = false; notice = null;
  }
  @override
  void initState() {
    super.initState();
    boundApi = widget.api;
    fence = widget.originalSession ?? boundApi.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    session = widget.api.sessionEvents.listen((_) {
      if (mounted && !fence()) setState(clear);
    });
    originEvents = widget.originInvalidations?.listen((_) {
      if (mounted && !fence()) setState(() { retired = true; clear(); });
    });
    if (active) load();
  }
  @override
  void didUpdateWidget(covariant ScheduledTariffView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.api, widget.api) || oldWidget.stationId != widget.stationId ||
        oldWidget.currency != widget.currency || oldWidget.precision != widget.precision ||
        !identical(oldWidget.originalSession, widget.originalSession) ||
        !identical(oldWidget.originInvalidations, widget.originInvalidations)) {
      retired = true;
      clear();
    }
  }
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final resumed = state == AppLifecycleState.resumed;
    if (mounted && foreground != resumed) setState(() { foreground = resumed; clear(); });
  }
  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);
    unawaited(session?.cancel());
    unawaited(originEvents?.cancel());
    for (final controller in [at, price, tax, commission]) { controller.dispose(); }
    super.dispose();
  }
  Future<void> load({bool afterPublish = false}) async {
    if (!active || (busy && !afterPublish)) return;
    setState(() { clear(); busy = true; });
    final epoch = generation;
    try {
      final raw = await boundApi.request(path);
      if (!current(epoch)) return;
      final parsed = ScheduledTariffReview.parse(raw, widget.stationId, widget.currency, widget.precision);
      setState(() {
        review = parsed;
        final source = parsed.pending ?? parsed.active;
        if (parsed.pending != null) at.text = (parsed.pending!['effective_from'] as String).replaceFirst(' ', 'T') + 'Z';
        if (source != null) {
          if (source['currency'] == widget.currency && source['minor_units'] == widget.precision) {
            price.text = minorDecimal(source['rate_minor_per_kwh'] as int, widget.precision);
          }
          tax.text = minorDecimal(source['tax_bps'] as int, 2);
          commission.text = minorDecimal(source['commission_bps'] as int, 2);
        }
      });
    } catch (error) {
      if (current(epoch)) {
        if (error is ApiException && [401, 419].contains(error.status)) {
          setState(clear); widget.onExpired(); return;
        }
        setState(() => notice = 'unavailable');
      }
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }
  String uuid() {
    final random = Random.secure();
    final bytes = List.generate(16, (_) => random.nextInt(256));
    bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
    final hex = bytes.map((n) => n.toRadixString(16).padLeft(2, '0')).join();
    return '${hex.substring(0,8)}-${hex.substring(8,12)}-${hex.substring(12,16)}-${hex.substring(16,20)}-${hex.substring(20)}';
  }
  Future<void> submit(ScheduledTariffReview expected, int epoch) async {
    if (!current(epoch) || !identical(review, expected) || busy || uncertain) return;
    final time = ScheduledTariffReview.utcSecond(at.text);
    final rate = decimalMinor(price.text, widget.precision), taxBps = decimalMinor(tax.text, 2, maximum: 10000),
        commissionBps = decimalMinor(commission.text, 2, maximum: 10000);
    if (time == null || time.isBefore(expected.clock.add(const Duration(seconds: 60))) ||
        time.isAfter(expected.clock.add(const Duration(days: 30))) ||
        (expected.pending != null && time != ScheduledTariffReview.utcSecond(expected.pending!['effective_from'], stored: true)) ||
        rate == null || taxBps == null || commissionBps == null) {
      setState(() => notice = 'invalid'); return;
    }
    final body = {'effective_at': at.text, 'expected_active_tariff_id': expected.active?['id'],
      'expected_pending_tariff_id': expected.pending?['id'], 'expected_currency': widget.currency,
      'expected_minor_units': widget.precision, 'rate_minor_per_kwh': rate, 'tax_bps': taxBps,
      'commission_bps': commissionBps, 'idempotency_key': uuid()};
    setState(() { busy = true; notice = null; });
    try {
      final receipt = await widget.api.request(path, method: 'POST', body: body);
      if (!current(epoch)) return;
      if (receipt is! Map || receipt['id'] is! int || receipt['id'] <= 0 ||
          receipt['id'] > 9007199254740991 || receipt['station_id'] != widget.stationId ||
          receipt['currency'] != widget.currency || receipt['minor_units'] != widget.precision ||
          receipt['rate_minor_per_kwh'] != rate || receipt['tax_bps'] != taxBps ||
          receipt['commission_bps'] != commissionBps ||
          ScheduledTariffReview.utcSecond(receipt['effective_from'], stored: true) != time) {
        throw const FormatException('Unverified schedule receipt.');
      }
      await load(afterPublish: true);
    } catch (error) {
      if (current(epoch)) {
        if (error is ApiException && [401, 419].contains(error.status)) {
          setState(clear); widget.onExpired(); return;
        }
        setState(() { uncertain = true; notice = 'uncertain'; });
      }
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }
  @override
  Widget build(BuildContext context) {
    final ar = EvStrings.of(context).arabic, snapshot = review, epoch = generation;
    String tr(String en, String arabic) => ar ? arabic : en;
    Widget field(String key, TextEditingController controller, String label, {bool readOnly = false}) =>
      TextField(key: Key(key), controller: controller, enabled: !busy && !uncertain,
        readOnly: readOnly, maxLength: 20, decoration: InputDecoration(labelText: label));
    return Scaffold(appBar: AppBar(title: Text(tr('Scheduled simulator pricing', 'التسعير التجريبي المجدول'))),
      body: !active ? const SizedBox.shrink() : ListView(padding: const EdgeInsets.all(16), children: [
        Text(tr('TEST only. UTC activation; no payment or charger command.', 'اختبار فقط. التفعيل بالتوقيت العالمي دون دفع أو أمر شحن.')),
        TextButton(onPressed: busy ? null : () { if (current(epoch)) load(); },
          child: Text(tr('Refresh schedule', 'تحديث الجدول'))),
        if (busy) const LinearProgressIndicator(),
        if (notice != null) Text(switch (notice) {
          'invalid' => tr('Review exact prices and activation time.', 'راجع السعر ووقت التفعيل.'),
          'uncertain' => tr('Refresh schedule before submitting again; the version may already be saved.', 'راجع الجدول قبل إعادة الإرسال؛ قد يكون الإصدار محفوظاً.'),
          _ => tr('Schedule unavailable', 'الجدول غير متاح'),
        }),
        if (snapshot != null) ...[
          Text('UTC · ${snapshot.clock.toIso8601String()}'),
          for (final pair in [(snapshot.active, tr('Current', 'الحالي')), (snapshot.pending, tr('Pending', 'المعلق'))])
            Text(pair.$1 == null ? '${pair.$2}: —' :
              '${pair.$2}: #${pair.$1!['id']} · ${minorDecimal(pair.$1!['rate_minor_per_kwh'] as int, pair.$1!['minor_units'] as int)} ${pair.$1!['currency']}/kWh · ${pair.$1!['effective_from']}'),
          field('schedule-activation', at, tr('Activation UTC (YYYY-MM-DDTHH:mm:ssZ)', 'التفعيل بالتوقيت العالمي'), readOnly: snapshot.pending != null),
          field('schedule-price', price, tr('Price per kWh', 'السعر لكل كيلوواط ساعة')),
          field('schedule-tax', tax, tr('Tax percentage', 'نسبة الضريبة')),
          field('schedule-commission', commission, tr('Commission percentage', 'نسبة العمولة')),
          FilledButton(key: const Key('submit-scheduled-tariff'), onPressed: busy || uncertain ? null : () => submit(snapshot, epoch),
            child: Text(snapshot.pending == null ? tr('Schedule pricing version', 'جدولة إصدار التسعير') : tr('Correct scheduled version', 'تصحيح الإصدار المجدول'))),
        ],
      ]));
  }
}
