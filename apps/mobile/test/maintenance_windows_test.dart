import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/maintenance_windows.dart';
import 'test_support.dart';

class MaintenanceApi extends FixtureApi {
  int creates=0, reads=0, deletes=0;
  Map<String,dynamic>? original;
  @override
  Future<dynamic> request(String path, {String method='GET', Map<String,dynamic>? body, Map<String,String> query=const {}}) async {
    if(method=='DELETE') { deletes++; return {}; }
    expect(path,'vendor-ops/companies/1/chargers/2/connectors/3/maintenance-windows');
    if(method=='POST') {
      creates++;
      if(original==null) {
        original=Map<String,dynamic>.from(body!);
        throw const ApiException(503,'PRIVATE LOST RESPONSE');
      }
      expect(body,original);
      return {'id':7};
    }
    expect(method,'GET');
    reads++;
    return {'current_page':1,'last_page':1,'total':original==null?0:1,'data':[
      if(original!=null){'id':7,'starts_at':original!['starts_at'],'ends_at':original!['ends_at'],'reason':original!['reason'],'cancelled_at':null},
    ]};
  }
}

Widget screen(MaintenanceApi api) => MaterialApp(home:MaintenanceWindowsView(api:api,companyId:1,chargerId:2,connectorId:3,canManage:true,operational:true,onExpired:(){}));

void main() {
  testWidgets('revoked maintenance view drops private rows and retained submit cannot write', (tester) async {
    final api=MaintenanceApi();
    addTearDown(api.close);
    tester.view.physicalSize=const Size(900,1600);
    tester.view.devicePixelRatio=1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    api.original={'starts_at':'2027-01-15 09:00:00','ends_at':'2027-01-15 10:00:00','reason':'PRIVATE maintenance reason'};
    await tester.pumpWidget(MaterialApp(home:MaintenanceWindowsView(api:api,companyId:1,chargerId:2,connectorId:3,canManage:true,operational:true,onExpired:(){})));
    await tester.pumpAndSettle();
    expect(find.text('PRIVATE maintenance reason'),findsOneWidget);
    expect(find.textContaining('2027-01-15 09:00:00'),findsNothing);
    final submit=tester.widget<FilledButton>(find.widgetWithText(FilledButton,'Schedule maintenance')).onPressed!;
    await api.forgetSession();
    await tester.pumpAndSettle();
    submit();
    await tester.pumpAndSettle();
    expect(find.text('PRIVATE maintenance reason'),findsNothing);
    expect(api.creates,0);
    expect(api.reads,1);
  });
  testWidgets('retained maintenance actions cannot survive session revocation', (tester) async {
    final api=MaintenanceApi();
    await tester.pumpWidget(screen(api));
    await tester.pumpAndSettle();
    final refresh=tester.widget<TextButton>(find.widgetWithText(TextButton,'Refresh')).onPressed!;
    final save=tester.widget<FilledButton>(find.widgetWithText(FilledButton,'Schedule maintenance')).onPressed!;
    await api.forgetSession();
    await tester.pumpAndSettle();
    refresh(); save();
    await tester.pumpAndSettle();
    expect(api.reads,1);
    expect(api.creates,0);
    expect(find.byType(TextFormField),findsNothing);
  });

  testWidgets('backgrounding retires maintenance cancellation consent', (tester) async {
    final api=MaintenanceApi()..original={'starts_at':'2027-01-15T09:00:00Z','ends_at':'2027-01-15T10:00:00Z','reason':'Planned connector inspection'};
    await tester.pumpWidget(screen(api));
    await tester.pumpAndSettle();
    final cancel=find.text('Cancel maintenance');
    await tester.scrollUntilVisible(cancel,150,scrollable:find.byType(Scrollable).first);
    await tester.tap(cancel);
    await tester.pumpAndSettle();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Confirm'));
    await tester.pumpAndSettle();
    expect(api.deletes,0);
    expect(api.reads,1);
  });

  testWidgets('uncertain scheduling freezes the original intent and only retries explicitly', (tester) async {
    final api=MaintenanceApi();
    await tester.pumpWidget(MaterialApp(home:MaintenanceWindowsView(api:api,companyId:1,chargerId:2,connectorId:3,canManage:true,operational:true,onExpired:(){})));
    await tester.pumpAndSettle();
    final fields=find.byType(TextFormField);
    await tester.enterText(fields.at(0),'2027-01-15T09:00:00Z');
    await tester.enterText(fields.at(1),'2027-01-15T10:00:00Z');
    await tester.enterText(fields.at(2),'Planned connector inspection');
    await tester.ensureVisible(find.text('Schedule maintenance'));
    await tester.tap(find.text('Schedule maintenance'));
    await tester.pumpAndSettle();
    await tester.pump(const Duration(seconds:30));
    expect(api.creates,1);
    expect(find.textContaining('PRIVATE LOST RESPONSE'),findsNothing);
    expect(tester.widget<TextFormField>(fields.first).enabled,false);
    expect(tester.widget<FilledButton>(find.widgetWithText(FilledButton,'Retry saved request')).onPressed,isNull);
    await tester.ensureVisible(find.text('Refresh'));
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(api.creates,1);
    await tester.ensureVisible(find.text('Retry saved request'));
    await tester.tap(find.text('Retry saved request'));
    await tester.pumpAndSettle();
    expect(api.creates,2);
    await tester.scrollUntilVisible(find.text('Planned connector inspection'),150,scrollable:find.byType(Scrollable).first);
    expect(find.text('Planned connector inspection'),findsOneWidget);
  });
}
