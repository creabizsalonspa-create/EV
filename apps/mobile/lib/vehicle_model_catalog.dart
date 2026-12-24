import 'dart:async';
import 'package:flutter/material.dart';
import 'api.dart';

String modelLabel(Map<String, dynamic> model) {
  return [
    model['make'], model['model'], model['variant'], model['model_year'],
  ].where((value) => value != null && value.toString().trim().isNotEmpty)
      .join(' ') + ' · ' + model['connector_type'].toString();
}

String modelText(BuildContext context, String en, String ar) =>
    Localizations.localeOf(context).languageCode == 'ar' ? ar : en;

/// Catalog assertions are Admin-curated, not independently manufacturer-verified.
class VehicleModelAssociationView extends StatefulWidget {
  final EvApi api;
  final int vehicleId;
  final String vehicleConnector;
  final VoidCallback onExpired;
  const VehicleModelAssociationView({
    super.key, required this.api, required this.vehicleId,
    required this.vehicleConnector, required this.onExpired,
  });
  @override
  State<VehicleModelAssociationView> createState() => _VehicleModelAssociationState();
}

class _VehicleModelAssociationState extends State<VehicleModelAssociationView> with WidgetsBindingObserver {
  final search = TextEditingController();
  Map<String, dynamic>? linked;
  List<Map<String, dynamic>> choices = [];
  int page = 1, lastPage = 1, generation = 0;
  late bool Function() accountFence;
  StreamSubscription<int>? events;
  bool foreground=true;
  bool get active=>mounted&&foreground&&accountFence();
  bool current(int ticket)=>active&&ticket==generation;
  void redact(){generation++;search.clear();linked=null;choices=[];selectedId=null;page=lastPage=1;busy=saving=false;error=success=null;}
  void subscribe(){final api=widget.api;events=api.sessionEvents.listen((_){if(mounted&&identical(api,widget.api)&&!accountFence())setState(redact);});}
  int? selectedId;
  bool busy = false, saving = false;
  String? error, success;
  String t(String en, String ar) => modelText(context, en, ar);

  // Catalog connector types are admin-sourced claims, not manufacturer proof
  // or a replacement for the vehicle's actual saved charging connector.
  bool validCatalogModel(Map<String,dynamic> record, {bool activeOnly=false}) {
    final id=record['id'], url=record['source_url'];
    return id is int && id>0 &&
        record['provenance']=='ADMIN_CURATED_UNVERIFIED' &&
        record['connector_type']==widget.vehicleConnector &&
        record['published'] is bool &&
        (!activeOnly || record['published']==true) &&
        url is String && url.startsWith('https://');
  }

  bool validLink(Map<String,dynamic> record) {
    if(record['vehicle_id']!=widget.vehicleId ||
       record['vehicle_connector_type']!=widget.vehicleConnector ||
       record['does_not_override_connector']!=true)return false;
    final id=record['model_id'], model=record['model'];
    if(id==null)return model==null;
    if(id is! int || model is! Map)return false;
    final linked=Map<String,dynamic>.from(model);
    return validCatalogModel(linked) && linked['id']==id;
  }

  @override
  void initState() {
    super.initState();
    accountFence=widget.api.sessionFence();
    final state=WidgetsBinding.instance.lifecycleState;
    foreground=state==null||state==AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);subscribe();
    if(active)reload();
  }

  @override
  void didUpdateWidget(covariant VehicleModelAssociationView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.vehicleId == widget.vehicleId &&
        oldWidget.vehicleConnector == widget.vehicleConnector &&
        identical(oldWidget.api, widget.api) && accountFence()) return;
    redact();
    if(!identical(oldWidget.api,widget.api)){
      unawaited(events?.cancel());accountFence=widget.api.sessionFence();subscribe();
    }
    if(active)reload();
  }
  @override
  void didChangeAppLifecycleState(AppLifecycleState state){
    final resumed=state==AppLifecycleState.resumed;
    if(!mounted||resumed==foreground)return;
    setState((){foreground=resumed;redact();});
  }
  @override
  void dispose(){generation++;WidgetsBinding.instance.removeObserver(this);unawaited(events?.cancel());search.dispose();super.dispose();}

  void failed(Object e) {
    if (e is ApiException && [401, 419].contains(e.status)) widget.onExpired();
    if (mounted) setState(() {
      error = e is ApiException && e.status == 409
          ? t('Model association changed. Refresh before saving.', 'تغير ارتباط الطراز. حدّث قبل الحفظ.')
          : e is StateError && e.message == 'Unexpected curated vehicle catalog; refresh before editing.'
              ? t('Unexpected curated vehicle catalog; refresh before editing.', 'كتالوج مركبات غير متوقع؛ حدّث قبل التعديل.')
          : e is StateError && e.message == 'Unexpected vehicle model save response; refresh before editing.'
              ? t('Unexpected vehicle model save response; refresh before editing.', 'استجابة حفظ غير متوقعة؛ حدّث قبل التعديل.')
          : e is StateError ? t('Unexpected vehicle model response; refresh before editing.', 'استجابة غير متوقعة لطراز المركبة؛ حدّث قبل التعديل.')
          : t('Catalog request not confirmed. Refresh before editing.', 'لم يتأكد طلب الكتالوج؛ حدّث قبل التعديل.');
    });
  }

  Future<void> reload([int target = 1]) async {
    if(!active||busy||saving||target<1)return;
    final ticket = ++generation, fence = accountFence;
    // A failed refresh must not leave a previous vehicle's editable link
    // visible while the backend response is uncertain.
    setState(() {
      busy=true;error=success=null;linked=null;choices=[];selectedId=null;
    });
    try {
      final current = await widget.api.request('vehicles/' +
          widget.vehicleId.toString() + '/model');
      if (!mounted || !foreground || ticket != generation || !fence()) return;
      final currentLink=Map<String,dynamic>.from(current as Map);
      if(!validLink(currentLink))
        throw StateError('Unexpected vehicle model response; refresh before editing.');
      // Filter at the API before pagination. Client-side filtering alone can
      // hide all compatible models behind pages of other connector types.
      final raw = await widget.api.request('vehicle-models', query: {
        'page': target.toString(),
        'connector_type': widget.vehicleConnector,
        if (search.text.trim().isNotEmpty) 'q': search.text.trim(),
      });
      if (!mounted || !foreground || ticket != generation || !fence()) return;
      final listing = ApiPage<Map<String, dynamic>>.fromJson(raw, (v) => v);
      if(listing.current!=target||listing.last<target||listing.total<0||listing.items.length>25||listing.items.length>listing.total||listing.items.map((m)=>m['id']).toSet().length!=listing.items.length||!listing.items.every((m)=>validCatalogModel(m,activeOnly:true)))
        throw StateError('Unexpected curated vehicle catalog; refresh before editing.');
      final models = listing.items;
      setState(() {
        linked = currentLink;
        page = listing.current;lastPage=listing.last;
        choices = models;
        // Keep the currently linked compatible choice selected on refresh.
        // An existing link can be on a different filtered page (or archived).
        final linkedId = current['model_id'];
        selectedId = models.isEmpty
            ? null
            : models.any((m) => m['id'] == linkedId)
                ? linkedId as int
                : models.first['id'] as int;
      });
    } catch (e) {
      if (current(ticket)) failed(e);
    } finally {
      if (current(ticket)) setState(() => busy=false);
    }
  }

  Future<void> save(int? modelId) async {
    if (!active || busy || saving || linked == null || (modelId!=null&&!choices.any((m)=>m['id']==modelId))) return;
    final ticket = ++generation, fence = accountFence;
    final expectedId = linked!['model_id'];
    setState(() {saving=true;error=success=null;});
    try {
      final result = await widget.api.request(
        'vehicles/' + widget.vehicleId.toString() + '/model',
        method:'PUT',
        body:{'model_id':modelId, 'expected_model_id':expectedId},
      );
      if (!mounted || !foreground || ticket != generation || !fence()) return;
      final saved=Map<String,dynamic>.from(result as Map);
      if(!validLink(saved) || saved['model_id']!=modelId)
        throw StateError('Unexpected vehicle model save response; refresh before editing.');
      setState(() {
        linked = saved;
        success = t('Vehicle model association saved.', 'تم حفظ ارتباط طراز المركبة.');
      });
    } catch (e) {
      if(current(ticket)){setState((){linked=null;choices=[];selectedId=null;});failed(e);}
    } finally {
      if (current(ticket)) setState(() => saving=false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final rendered=generation;
    bool live()=>current(rendered)&&!busy&&!saving;
    VoidCallback guard(VoidCallback action)=>(){if(live())action();};
    if(!active)return Scaffold(appBar:AppBar(title:Text(t('Vehicle model catalog','كتالوج طراز المركبة'))),body:const SizedBox.shrink());
    final model = linked?['model'];
    final linkedModel = model is Map ? Map<String,dynamic>.from(model) : null;
    return Scaffold(
      appBar: AppBar(title: Text(t('Vehicle model catalog', 'كتالوج طراز المركبة'))),
      body: SafeArea(child: ListView(padding:const EdgeInsets.all(16),children:[
        Text(t(
          'Catalog records are curated by an Admin and not manufacturer-verified. Linking a model does not change the vehicle connector or live charging permissions.',
          'تدير الإدارة سجلات الكتالوج دون تحقق من الشركة المصنعة. ربط الطراز لا يغير موصل المركبة أو صلاحيات الشحن المباشر.',
        )),
        Text(t('Vehicle connector: ', 'موصل المركبة: ')+widget.vehicleConnector),
        if (busy||saving) LinearProgressIndicator(semanticsLabel:t('Updating vehicle model catalog','جارٍ تحديث كتالوج طراز المركبة')),
        if (error != null) Semantics(liveRegion:true,
          child:Text(error!,key:const Key('model-link-error'))),
        if (success != null) Semantics(liveRegion:true,
          child:Text(success!,key:const Key('model-link-success'))),
        if (linked != null) ...[
          Text(linkedModel == null
              ? t('No catalog model linked.', 'لا يوجد طراز مرتبط.')
              : t('Linked: ', 'مرتبط: ') + modelLabel(linkedModel) +
                (linkedModel['published'] == false
                    ? t(' (archived)', ' (مؤرشف)') : '')),
          TextField(
            key:const Key('model-search'),
            controller:search,maxLength:100,enabled:!saving&&!busy,textInputAction:TextInputAction.search,
            decoration:InputDecoration(
              labelText:t('Search make or model', 'البحث عن العلامة أو الطراز'),
              suffixIcon:IconButton(icon:const Icon(Icons.search),tooltip:t('Search catalog','بحث في الكتالوج'),
                onPressed:busy || saving ? null : guard(()=>reload(1))),
            ),
            onSubmitted:(_) {if(live())reload(1);},
          ),
          if (choices.isEmpty)
            Text(t('No compatible published models on this page.',
                   'لا توجد طرازات منشورة متوافقة في هذه الصفحة.')),
          if (choices.isNotEmpty)
            DropdownButtonFormField<int>(
              key:ValueKey('model-options-$page-$selectedId'),
              initialValue:selectedId,
              decoration:InputDecoration(labelText:t('Select model', 'اختر الطراز')),
              items:choices.map((m)=>DropdownMenuItem<int>(
                value:m['id'] as int,child:Text(modelLabel(m),
                  overflow:TextOverflow.ellipsis),
              )).toList(),
              onChanged:busy || saving ? null : (v){if(live())setState(()=>selectedId=v);},
            ),
          if (selectedId != null)
            for (final choice in choices)
              if (choice['id'] == selectedId && choice['source_url'] is String)
                SelectableText(
                  t('Admin-provided reference: ', 'المرجع المقدم من الإدارة: ') +
                  choice['source_url'].toString(),
                ),
          FilledButton(
            key:const Key('model-link-save'),
            onPressed:busy || saving || selectedId==null
              ? null : guard(()=>save(selectedId)),
            child:Text(t('Link selected model', 'ربط الطراز المحدد')),
          ),
          TextButton(
            key:const Key('model-link-clear'),
            onPressed:busy || saving || linked?['model_id']==null
              ? null : guard(()=>save(null)),
            child:Text(t('Remove model link', 'إزالة ارتباط الطراز')),
          ),
          Row(children:[
            TextButton(onPressed:busy||saving||page<=1 ? null : guard(()=>reload(page-1)),
              child:Text(t('Previous', 'السابق'))),
            Text('$page / $lastPage'),
            TextButton(onPressed:busy||saving||page>=lastPage ? null : guard(()=>reload(page+1)),
              child:Text(t('Next', 'التالي'))),
          ]),
        ],
        TextButton.icon(
          onPressed:busy||saving ? null : guard(()=>reload(page)),
          icon:const Icon(Icons.refresh),label:Text(t('Refresh catalog', 'تحديث الكتالوج')),
        ),
      ])),
    );
  }
}

/// The controller returns the canonical persisted catalog record for POST/PUT.
/// A successful HTTP status alone is not evidence of the requested revision.
bool matchesCatalogWrite(dynamic receipt, Map<String,dynamic> submitted, {int? id}) {
  if(receipt is! Map || receipt['id'] is! int || receipt['id']<=0 ||
      (id!=null&&receipt['id']!=id) ||
      receipt['provenance']!='ADMIN_CURATED_UNVERIFIED' ||
      receipt['revision'] is! int ||
      receipt['revision']!=(id==null?1:(submitted['revision'] as int)+1))return false;
  for(final key in ['make','model','variant','model_year','connector_type','source_url','published']){
    if(!receipt.containsKey(key)||receipt[key]!=submitted[key])return false;
  }
  return receipt['published'] is bool &&
      (receipt['model_year']==null||receipt['model_year'] is int);
}

/// Admin curation, not a statement of manufacturer-verified EV specifications.
class AdminVehicleModelCatalogView extends StatefulWidget {
  final EvApi api;
  final VoidCallback onExpired;
  const AdminVehicleModelCatalogView({
    super.key,required this.api,required this.onExpired,
  });
  @override
  State<AdminVehicleModelCatalogView> createState()=>_AdminVehicleModelCatalogState();
}

class _AdminVehicleModelCatalogState extends State<AdminVehicleModelCatalogView> with WidgetsBindingObserver {
  final make=TextEditingController(), model=TextEditingController();
  final variant=TextEditingController(), year=TextEditingController();
  final source=TextEditingController(), query=TextEditingController();
  List<Map<String,dynamic>> rows=[];
  Map<String,dynamic>? editing;
  String connector='CCS2';
  bool published=false, loading=false, saving=false;
  int page=1, lastPage=1, generation=0;
  late bool Function() accountFence;
  StreamSubscription<int>? events;
  bool foreground=true, reviewed=false;
  bool get active=>mounted&&foreground&&accountFence();
  bool current(int ticket)=>active&&ticket==generation;
  void subscribe(){final api=widget.api;events=api.sessionEvents.listen((_){if(mounted&&identical(api,widget.api)&&!accountFence())setState(redact);});}
  void redact(){generation++; for(final c in [make,model,variant,year,source,query]){c.clear();} rows=[];editing=null;connector='CCS2';page=lastPage=1;published=loading=saving=reviewed=false;error=success=null;}
  String? error,success;
  String t(String en,String ar)=>modelText(context,en,ar);

  @override
  void initState() {
    super.initState();
    accountFence=widget.api.sessionFence();
    final state=WidgetsBinding.instance.lifecycleState;
    foreground=state==null||state==AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);subscribe();
    if(active)load();
  }
  @override
  void didUpdateWidget(covariant AdminVehicleModelCatalogView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (identical(oldWidget.api,widget.api) && accountFence()) return;
    redact();
    if(!identical(oldWidget.api,widget.api)){unawaited(events?.cancel());accountFence=widget.api.sessionFence();subscribe();}
    if(active)load();
  }
  @override
  void didChangeAppLifecycleState(AppLifecycleState state){final resumed=state==AppLifecycleState.resumed;if(!mounted||resumed==foreground)return;setState((){foreground=resumed;redact();});}
  @override
  void dispose() {
    generation++;
    WidgetsBinding.instance.removeObserver(this);unawaited(events?.cancel());
    for (final c in [make,model,variant,year,source,query]) {c.dispose();}
    super.dispose();
  }

  void failed(Object e) {
    if (e is ApiException && [401, 419].contains(e.status)) widget.onExpired();
    if (mounted) setState(()=>error=e is ApiException&&e.status==409
      ? t('Record changed. Refresh to edit again.', 'تغير السجل؛ حدث قبل التعديل.')
      : t('Catalog request not confirmed. Refresh before editing.', 'لم يتأكد طلب الكتالوج؛ حدّث قبل التعديل.'));
  }

  void edit(Map<String,dynamic>? entry) {
    setState(() {
      editing=entry;
      make.text=entry?['make']?.toString()??'';
      model.text=entry?['model']?.toString()??'';
      variant.text=entry?['variant']?.toString()??'';
      year.text=entry?['model_year']?.toString()??'';
      source.text=entry?['source_url']?.toString()??'';
      connector=entry?['connector_type']?.toString()??'CCS2';
      published=entry?['published']==true;
      error=success=null;
    });
  }

  Future<void> load([int target=1]) async {
    if(!active||loading||saving||target<1)return;
    final ticket=++generation;
    setState(() {loading=true;reviewed=false;rows=[];editing=null;error=success=null;
      for(final c in [make,model,variant,year,source]){c.clear();}
      connector='CCS2';published=false;
    });
    try {
      final raw=await widget.api.request('vehicle-models',query:{
        'page':target.toString(),'include_archived':'1',
        if(query.text.trim().isNotEmpty)'q':query.text.trim(),
      });
      if (!current(ticket)) return;
      final data=ApiPage<Map<String,dynamic>>.fromJson(raw,(v)=>v);
      final ids=<int>{};
      if(data.current!=target||data.last<target||data.total<0||data.items.length>25||data.items.length>data.total||data.items.any((r)=>r['id'] is! int||r['id']<=0||!ids.add(r['id'] as int)||r['revision'] is! int||r['revision']<1||r['published'] is! bool||r['provenance']!='ADMIN_CURATED_UNVERIFIED'||!['CCS2','Type2','CHAdeMO'].contains(r['connector_type'])))throw const FormatException('Invalid catalog page');
      setState(() {page=data.current;lastPage=data.last;rows=data.items;reviewed=true;});
    } catch (e) {
      if(current(ticket))failed(e);
    } finally {
      if(current(ticket))setState(()=>loading=false);
    }
  }

  Future<void> publish(Map<String,dynamic> entry) async {
    if(!active||!reviewed||saving||loading||!rows.any((r)=>identical(r,entry)))return;
    final ticket=++generation;
    setState(() {saving=true;error=success=null;});
    try {
      final body=<String,dynamic>{
        for(final key in ['make','model','variant','model_year','connector_type','source_url'])
          key:entry[key],
        'revision':entry['revision'],'published':entry['published']!=true,
      };
      final receipt=await widget.api.request('vehicle-models/'+entry['id'].toString(),
        method:'PUT',body:body);
      if(!current(ticket))return;
      if(!matchesCatalogWrite(receipt,body,id:entry['id'] as int))throw const FormatException('Unconfirmed catalog publication');
      setState(()=>saving=false);
      await load(page);
    }catch(e) {
      if(current(ticket)){setState((){reviewed=false;rows=[];editing=null;});failed(e);}
    }finally {
      if(current(ticket))setState(()=>saving=false);
    }
  }

  Future<void> save() async {
    if(!active||!reviewed||saving||loading)return;
    final y=year.text.trim().isEmpty?null:int.tryParse(year.text.trim());
    if(make.text.trim().length<2||model.text.trim().isEmpty||
       !source.text.trim().startsWith('https://')||
       (year.text.trim().isNotEmpty&&(y==null||y<1990||y>2100))) {
      setState(()=>error=t('Check required fields, HTTPS source URL and year.',
        'تحقق من الحقول المطلوبة والرابط HTTPS وسنة الطراز.'));
      return;
    }
    final body=<String,dynamic>{
      'make':make.text.trim(),'model':model.text.trim(),
      'variant':variant.text.trim().isEmpty?null:variant.text.trim(),
      'model_year':y,'connector_type':connector,
      'source_url':source.text.trim(),'published':published,
      if(editing!=null)'revision':editing!['revision'],
    };
    final ticket=++generation;
    setState(() {saving=true;error=success=null;});
    try {
      final id=editing?['id'] as int?;
      final receipt=await widget.api.request(id==null?'vehicle-models':'vehicle-models/$id',
         method:id==null?'POST':'PUT',body:body);
      if(!current(ticket))return;
      if(!matchesCatalogWrite(receipt,body,id:id))throw const FormatException('Unconfirmed catalog write');
      edit(null);
      setState(()=>saving=false);
      // load() increments the request generation; accept only that exact
      // follow-up reload, never a later account/selection transition.
      final refreshTicket=generation+1;
      await load(1);
      if(current(refreshTicket)&&reviewed)
        setState(()=>success=t('Catalog record saved.','تم حفظ سجل الكتالوج.'));
    }catch(e) {
      if(current(ticket)){setState((){reviewed=false;rows=[];editing=null;});failed(e);}
    }finally {
      if(current(ticket))setState(()=>saving=false);
    }
  }

  Widget field(String name,String en,String ar,TextEditingController controller,
      {TextInputType keyboard=TextInputType.text,int max=100})=>
    TextFormField(key:Key('admin-model-'+name),controller:controller,
      maxLength:max,keyboardType:keyboard,enabled:active&&reviewed&&!loading&&!saving,
      decoration:InputDecoration(labelText:t(en,ar)));

  @override
  Widget build(BuildContext context){
    final rendered=generation;
    bool live()=>current(rendered)&&!loading&&!saving;
    VoidCallback guard(VoidCallback action)=>(){if(live())action();};
    return Scaffold(
    appBar:AppBar(title:Text(t('Curated vehicle catalog','كتالوج المركبات المنسق'))),
    body:SafeArea(child:ListView(padding:const EdgeInsets.all(16),children:[
      Text(t('Admin-sourced entries require an HTTPS reference. Publishing does not certify vehicle specifications.',
        'تتطلب السجلات رابط مصدر HTTPS؛ النشر لا يصادق على مواصفات المركبات.')),
      if(loading||saving)LinearProgressIndicator(semanticsLabel:t('Updating catalog','جارٍ تحديث الكتالوج')),
      if(error!=null)Semantics(liveRegion:true,
        child:Text(error!,key:const Key('admin-model-error'))),
      if(success!=null)Semantics(liveRegion:true,
        child:Text(success!,key:const Key('admin-model-success'))),
      TextField(controller:query,maxLength:100,enabled:active&&!loading&&!saving,textInputAction:TextInputAction.search,
        decoration:InputDecoration(labelText:t('Search catalog','بحث في الكتالوج'),
          suffixIcon:IconButton(icon:const Icon(Icons.search),tooltip:t('Search catalog','بحث في الكتالوج'),
            onPressed:!active||loading||saving?null:guard(()=>load(1)))),
        onSubmitted:(_){if(live())load(1);}),
      TextButton(onPressed:!active||loading||saving?null:guard(()=>load(page)),child:Text(t('Refresh catalog','تحديث الكتالوج'))),
      Text(editing==null?t('Create catalog entry','إنشاء سجل في الكتالوج')
        :t('Edit catalog entry','تعديل سجل الكتالوج'),
        style:Theme.of(context).textTheme.titleMedium),
      field('make','Make / brand','العلامة التجارية',make,max:80),
      field('model','Model','الطراز',model),
      field('variant','Variant (optional)','الفئة (اختياري)',variant),
      field('year','Model year (optional)','سنة الطراز (اختياري)',year,
        keyboard:TextInputType.number,max:4),
      field('source','HTTPS source URL','رابط المصدر HTTPS',source,max:500),
      DropdownButtonFormField<String>(
        key:ValueKey('admin-model-connector-'+connector),initialValue:connector,
        decoration:InputDecoration(labelText:t('Catalog connector claim','الموصل بحسب الكتالوج')),
        items:['CCS2','Type2','CHAdeMO'].map((c)=>DropdownMenuItem(
          value:c,child:Text(c))).toList(),
        onChanged:!active||!reviewed||loading||saving?null:(v){if(live())setState(()=>connector=v??'CCS2');},
      ),
      CheckboxListTile(value:published,
        title:Text(t('Published for customers','منشور للعملاء')),
        onChanged:!active||!reviewed||loading||saving?null:(v){if(live())setState(()=>published=v==true);}),
      FilledButton(key:const Key('admin-model-save'),onPressed:!active||!reviewed||loading||saving?null:guard(()=>save()),
        child:Text(t('Save catalog entry','حفظ سجل الكتالوج'))),
      if(editing!=null)TextButton(onPressed:!active||loading||saving?null:guard(()=>edit(null)),
        child:Text(t('Cancel edit','إلغاء التعديل'))),
      const Divider(),
      Text(t('Catalog records','سجلات الكتالوج'),style:Theme.of(context).textTheme.titleMedium),
      if(reviewed&&rows.isEmpty&&!loading)Text(t('No catalog entries yet.','لا توجد سجلات بعد.')),
      for(final entry in rows)
        Card(child:Column(children:[
          ListTile(title:Text(modelLabel(entry)),
            subtitle:Text(entry['published']==true?t('Published','منشور'):t('Archived','مؤرشف'))),
          Wrap(children:[
            TextButton(onPressed:!reviewed||loading||saving?null:guard(()=>edit(entry)),
              child:Text(t('Edit','تعديل'))),
            TextButton(onPressed:!reviewed||loading||saving?null:guard(()=>publish(entry)),
              child:Text(entry['published']==true?t('Archive','أرشفة'):t('Publish','نشر'))),
          ]),
        ])),
      Row(children:[
        TextButton(onPressed:loading||saving||page<=1?null:guard(()=>load(page-1)),
          child:Text(t('Previous','السابق'))),
        Text('$page / $lastPage'),
        TextButton(onPressed:loading||saving||page>=lastPage?null:guard(()=>load(page+1)),
          child:Text(t('Next','التالي'))),
      ]),
    ])),
  );
  }
}
