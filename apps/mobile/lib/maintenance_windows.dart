import 'dart:async';
import 'package:flutter/material.dart';
import 'api.dart';
import 'strings.dart';
import 'reservation_times.dart' show serverEventTime;

String maintenanceTitle(BuildContext c) => Localizations.localeOf(c).languageCode == 'ar' ? 'الصيانة المجدولة' : 'Scheduled maintenance';

class MaintenanceWindowsView extends StatefulWidget {
  final EvApi api;
  final int companyId, chargerId, connectorId;
  final bool canManage, operational;
  final VoidCallback onExpired;
  const MaintenanceWindowsView({super.key, required this.api, required this.companyId, required this.chargerId, required this.connectorId, required this.canManage, required this.operational, required this.onExpired});
  @override
  State<MaintenanceWindowsView> createState() => _MaintenanceState();
}

class _MaintenanceState extends State<MaintenanceWindowsView> with WidgetsBindingObserver {
  final form = GlobalKey<FormState>();
  final start = TextEditingController(), end = TextEditingController(), reason = TextEditingController();
  ApiPage<Map<String,dynamic>>? data;
  Map<String,dynamic>? pending;
  String key = operationKey();
  Object? error;
  bool busy = false, foreground = true, confirming = false;
  late bool Function() owner;
  StreamSubscription<int>? events;
  bool get active => mounted && foreground && owner();
  bool current(int epoch) => active && epoch == generation;
  bool acceptsFailure(Object e, int epoch) => mounted && foreground && epoch == generation && (owner() || e is ApiException && e.endsCurrentSession);
  int targetPage = 1;
  void subscribe() {
    final api = widget.api;
    events = api.sessionEvents.listen((_) {
      if (mounted && identical(api, widget.api) && !owner()) setState(() => redact());
    });
  }
  void redact({bool keepPending = false}) {
    generation++; data = null; error = null; busy = confirming = false;
    start.clear(); end.clear(); reason.clear();
    if (!keepPending) { pending = null; key = operationKey(); targetPage = 1; }
  }
  int generation = 0;
  String get path => 'vendor-ops/companies/${widget.companyId}/chargers/${widget.chargerId}/connectors/${widget.connectorId}/maintenance-windows';
  String tr(String en, String ar) => Localizations.localeOf(context).languageCode == 'ar' ? ar : en;
  @override
  void initState() {
    super.initState(); owner = widget.api.sessionFence();
    final state = WidgetsBinding.instance.lifecycleState;
    foreground = state == null || state == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this); subscribe();
    if (active) load();
  }
  @override
  void didUpdateWidget(covariant MaintenanceWindowsView old) {
    super.didUpdateWidget(old);
    if (!identical(old.api, widget.api) || old.companyId != widget.companyId || old.chargerId != widget.chargerId || old.connectorId != widget.connectorId || old.canManage != widget.canManage || old.operational != widget.operational) {
      redact();
      if (!identical(old.api, widget.api)) { unawaited(events?.cancel()); owner = widget.api.sessionFence(); subscribe(); }
      if (active) load();
    }
  }
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final resumed = state == AppLifecycleState.resumed;
    if (!mounted || resumed == foreground) return;
    setState(() { foreground = resumed; redact(keepPending: owner()); });
  }
  @override
  void dispose() {generation++; WidgetsBinding.instance.removeObserver(this); unawaited(events?.cancel()); start.dispose();end.dispose();reason.dispose();super.dispose();}
  void fail(Object e) {
    if (!mounted) return;
    setState(() {error=e; data=null;});
    if (e is ApiException && [401,419].contains(e.status)) widget.onExpired();
  }
  Future<void> load({int page=1}) async {
    if (!active || busy || confirming || page < 1 || page > 100000) return;
    final epoch=++generation;
    targetPage = page;
    setState(() { busy=true; data=null; error=null; });
    try {
      final response=await widget.api.request(path,query:{'page':'$page'});
      if (!current(epoch)) return;
      final parsed = ApiPage<Map<String,dynamic>>.fromJson(response,(v)=>v);
      final ids = <int>{};
      if (parsed.current != page || parsed.last < page || parsed.total < 0 || parsed.items.length > 25 || parsed.items.length > parsed.total || parsed.items.any((row) => row['id'] is! int || row['id'] <= 0 || !ids.add(row['id'] as int))) throw const FormatException('Invalid maintenance page');
      setState((){data=parsed;error=null;});
    } catch(e) {if(acceptsFailure(e,epoch)) fail(e);}
    finally {if(mounted && epoch==generation)setState(()=>busy=false);}
  }
  String? utc(String? raw) {
    final text=raw?.trim()??'';
    final date=DateTime.tryParse(text);
    return RegExp(r'^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$').hasMatch(text) && date!=null && date.toUtc().toIso8601String().replaceFirst('.000Z','Z')==text ? null : tr('Use a valid UTC timestamp, e.g. 2027-01-15T09:00:00Z','استخدم وقت UTC صالحاً مثل 2027-01-15T09:00:00Z');
  }
  Future<void> save() async {
    if (!active || busy || confirming || !widget.canManage || data == null) return;
    if(pending==null && !(form.currentState?.validate() ?? false))return;
    pending??={'starts_at':start.text.trim(),'ends_at':end.text.trim(),'reason':reason.text.trim(),'idempotency_key':key};
    final epoch = ++generation;
    final intent = Map<String,dynamic>.from(pending!);
    setState((){busy=true;error=null;});
    try {
      await widget.api.request(path,method:'POST',body:intent);
      if(!current(epoch))return;
      pending=null;key=operationKey();start.clear();end.clear();reason.clear();
      setState(() {busy=false; data=null;});
      await load();
    } catch(e) {
      if (!acceptsFailure(e,epoch)) return;
      if(e is ApiException && [409,422].contains(e.status)) {pending=null;key=operationKey();}
      fail(e);
    }
    finally {if(mounted && epoch==generation)setState(()=>busy=false);}
  }
  Future<void> cancel(int id) async {
    if (!active || busy || confirming || pending != null || !widget.canManage || !widget.operational || !(data?.items.any((row) => row['id'] == id && row['cancelled_at'] == null) ?? false)) return;
    final reviewed = generation;
    setState(() => confirming = true);
    bool? accepted;
    try { accepted=await showDialog<bool>(context:context,builder:(context)=>AlertDialog(
      title:Text(tr('Cancel maintenance','إلغاء الصيانة')),
      content:Text(tr('Remove this admission block? No charger command or physical-readiness verification occurs.','إزالة منع القبول؟ لا يُرسل أمر للشاحن ولا يتم التحقق من الجاهزية الفعلية.')),
      actions:[TextButton(onPressed:()=>Navigator.pop(context,false),child:Text(tr('Back','رجوع'))),FilledButton(onPressed:()=>Navigator.pop(context,true),child:Text(tr('Confirm','تأكيد')))],
    )); } finally { if (current(reviewed)) setState(() => confirming=false); }
    if(!current(reviewed) || accepted!=true || busy || !widget.canManage || !widget.operational)return;
    final epoch = ++generation, page = targetPage;
    setState((){busy=true;error=null;data=null;});
    try {await widget.api.request('$path/$id',method:'DELETE');if(current(epoch)){setState(()=>busy=false);await load(page:page);}}
    catch(e){if(acceptsFailure(e,epoch))fail(e);}finally{if(mounted && epoch==generation)setState(()=>busy=false);}
  }
  @override
  Widget build(BuildContext context) {
    final rendered = generation, locked = busy || confirming;
    VoidCallback guard(VoidCallback action) => () {if(current(rendered) && !busy && !confirming) action();};
    if(!active) return Scaffold(appBar:AppBar(title:Text(maintenanceTitle(context))),body:Center(child:Text(tr('Private maintenance history hidden','سجل الصيانة الخاص مخفي'))));
    return Scaffold(
    appBar:AppBar(title:Text(maintenanceTitle(context))),
    body:ListView(padding:const EdgeInsets.all(16),children:[
      Text(tr('UTC intervals block new bookings and starts only. Resolve existing reservations first. Active sessions are not stopped; physical maintenance readiness is not verified.','فترات UTC تمنع الحجوزات والبدء الجديد فقط. عالج الحجوزات الحالية أولاً. لا تتوقف الجلسات النشطة ولا يُتحقق من جاهزية الصيانة الفعلية.')),
      if(busy)LinearProgressIndicator(semanticsLabel:tr('Loading maintenance windows','جارٍ تحميل فترات الصيانة')),
      if(error!=null)Semantics(liveRegion:true,child:Text(EvStrings.of(context).t(errorKey(error!)))),
      TextButton(onPressed:locked?null:guard(()=>load(page:targetPage)),child:Text(tr('Refresh','تحديث'))),
      if(widget.canManage)Form(key:form,child:Column(children:[
        TextFormField(controller:start,enabled:!locked && pending==null && data!=null,decoration:InputDecoration(labelText:tr('Starts UTC (YYYY-MM-DDTHH:mm:ssZ)','البداية UTC (YYYY-MM-DDTHH:mm:ssZ)')),validator:utc),
        TextFormField(controller:end,enabled:!locked && pending==null && data!=null,decoration:InputDecoration(labelText:tr('Ends UTC (YYYY-MM-DDTHH:mm:ssZ)','النهاية UTC (YYYY-MM-DDTHH:mm:ssZ)')),validator:utc),
        TextFormField(controller:reason,enabled:!locked && pending==null && data!=null,maxLength:1000,decoration:InputDecoration(labelText:tr('Maintenance reason','سبب الصيانة')),validator:(v)=>(v?.trim().length??0)<10?tr('Enter at least 10 characters','أدخل ١٠ أحرف على الأقل'):null),
        if(pending!=null)Text(tr('The original request is retained. Refresh saved windows or explicitly retry the same request; it is never replayed automatically.','تم الاحتفاظ بالطلب الأصلي. حدّث الفترات المحفوظة أو أعد المحاولة صراحة بنفس الطلب؛ لا يعاد تلقائياً.')),
        FilledButton(onPressed:locked || data==null?null:guard(()=>save()),child:Text(pending==null?tr('Schedule maintenance','جدولة الصيانة'):tr('Retry saved request','إعادة الطلب المحفوظ'))),
      ])),
      for(final row in data?.items??<Map<String,dynamic>>[])Card(child:Padding(padding:const EdgeInsets.all(12),child:Column(children:[
        Text('${serverEventTime(context, row['starts_at'])} → ${serverEventTime(context, row['ends_at'])}'),Text('${row['reason']}'),
        if(row['cancelled_at']!=null)Text(tr('Maintenance cancelled','أُلغيت الصيانة'))
        else if(widget.canManage && widget.operational)TextButton(onPressed:locked || pending!=null?null:guard(()=>cancel(row['id'] as int)),child:Text(tr('Cancel maintenance','إلغاء الصيانة'))),
      ]))),
      if((data?.current??1)>1)TextButton(onPressed:locked?null:guard(()=>load(page:data!.current-1)),child:Text(tr('Previous','السابق'))),
      if((data?.current??1)<(data?.last??1))TextButton(onPressed:locked?null:guard(()=>load(page:data!.current+1)),child:Text(tr('Next','التالي'))),
    ]),
  );
  }
}
