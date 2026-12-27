<?php

use App\Http\Controllers\ChargerAdmissionController;
use App\Http\Controllers\ChargerAvailabilityController;
use App\Http\Controllers\ChargerCertificateController;
use App\Http\Controllers\ChargerConfigurationController;
use App\Http\Controllers\ChargerDiagnosticLogController;
use App\Http\Controllers\ChargerDiagnosticsController;
use App\Http\Controllers\ChargerFirmwareController;
use App\Http\Controllers\ChargerLiveConnectorsController;
use App\Http\Controllers\ChargerResetController;
use App\Http\Controllers\ChargerSourceRegistrationController;
use App\Http\Controllers\ChargingRepairController;
use App\Http\Controllers\ConnectorTopologyController;
use App\Http\Controllers\DirectConnectorReviewController;
use App\Http\Controllers\MaintenanceWindowController;
use App\Http\Controllers\OperationalAnalyticsController;
use App\Http\Controllers\VendorAgreementController;
use App\Http\Controllers\VendorOpsController as V;
use App\Http\Controllers\VendorStaffChargingReadController;
use Illuminate\Support\Facades\Route;

Route::get('/companies/{company}/chargers/{charger}/source-registration', [ChargerSourceRegistrationController::class, 'show'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/source-registration', [ChargerSourceRegistrationController::class, 'prepare'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/source-registration/{registration}/register', [ChargerSourceRegistrationController::class, 'register'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}')->where('registration', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/source-registration/{registration}/recover-readback', [ChargerSourceRegistrationController::class, 'recoverReadback'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}')->where('registration', '[0-9]{1,18}');

Route::get('/companies', [V::class, 'companies']);
Route::post('/companies', [V::class, 'createCompany']);
Route::get('/companies/{company}', [V::class, 'company']);
Route::get('/companies/{company}/charging-sessions/{session}/meter-history', [VendorStaffChargingReadController::class, 'meters'])->where('company', '[0-9]{1,18}')->where('session', '[0-9]{1,18}');
Route::get('/companies/{company}/charging-sessions', [VendorStaffChargingReadController::class, 'index'])->where('company', '[0-9]{1,18}');
Route::get('/companies/{company}/agreement', [VendorAgreementController::class, 'show']);
Route::post('/companies/{company}/agreement/publish', [VendorAgreementController::class, 'publish'])->middleware('throttle:authentication');
Route::post('/companies/{company}/agreement/withdraw', [VendorAgreementController::class, 'withdraw'])->middleware('throttle:authentication');
Route::post('/companies/{company}/agreement/accept', [VendorAgreementController::class, 'accept']);
Route::get('/companies/{company}/agreement/receipts/{receipt}', [VendorAgreementController::class, 'receipt'])->whereUuid('receipt');
Route::get('/companies/{company}/documents', [V::class, 'documents']);
Route::post('/companies/{company}/documents', [V::class, 'upload']);
Route::get('/companies/{company}/documents/{document}', [V::class, 'download']);
Route::post('/companies/{company}/submit', [V::class, 'submit']);
Route::post('/companies/{company}/review', [V::class, 'review']);
Route::get('/companies/{company}/staff', [V::class, 'staff']);
Route::post('/companies/{company}/staff', [V::class, 'invite']);
Route::get('/staff-invitations', [V::class, 'invitations']);
Route::post('/staff-invitations/{membership}/accept', [V::class, 'accept']);
Route::delete('/companies/{company}/staff/{membership}', [V::class, 'revoke']);
Route::patch('/companies/{company}/staff/{membership}/permissions', [V::class, 'updateStaffPermissions']);
Route::get('/companies/{company}/catalog-stations', [V::class, 'catalogStations']);
Route::get('/companies/{company}/sites', [V::class, 'sites']);
Route::post('/companies/{company}/sites', [V::class, 'createSite']);
Route::get('/companies/{company}/sites/{site}/chargers', [V::class, 'chargers']);
Route::post('/companies/{company}/sites/{site}/chargers', [V::class, 'createCharger']);
Route::get('/companies/{company}/chargers/{charger}/connectors', [V::class, 'connectors']);
Route::post('/companies/{company}/chargers/{charger}/connectors', [V::class, 'createConnector']);
Route::patch('/companies/{company}/chargers/{charger}/connectors/{connector}/maintenance', [V::class, 'maintenance']);
Route::get('/companies/{company}/chargers/{charger}/connectors/{connector}/maintenance-windows', [MaintenanceWindowController::class, 'index']);
Route::post('/companies/{company}/chargers/{charger}/connectors/{connector}/maintenance-windows', [MaintenanceWindowController::class, 'create']);
Route::delete('/companies/{company}/chargers/{charger}/connectors/{connector}/maintenance-windows/{window}', [MaintenanceWindowController::class, 'cancel'])->where('window', '[0-9]{1,18}');

Route::patch('/companies/{company}', [V::class, 'updateCompany']);
Route::get('/companies/{company}/reviews', [V::class, 'reviews']);

Route::get('/companies/{company}/chargers/{charger}/evses', [ConnectorTopologyController::class, 'evses']);
Route::get('/companies/{company}/chargers/{charger}/source-options', [ConnectorTopologyController::class, 'sources']);
Route::post('/companies/{company}/chargers/{charger}/evses', [ConnectorTopologyController::class, 'createEvse']);
Route::post('/companies/{company}/chargers/{charger}/evses/{evse}/connectors/{connector}/mapping', [ConnectorTopologyController::class, 'map']);

Route::get('/companies/{company}/chargers/{charger}/admission', [ChargerAdmissionController::class, 'show']);
Route::get('/companies/{company}/chargers/{charger}/source-diagnostics', ChargerDiagnosticsController::class);
Route::get('/companies/{company}/chargers/{charger}/live-connectors', ChargerLiveConnectorsController::class);
Route::get('/companies/{company}/chargers/{charger}/direct-connector-reviews', [DirectConnectorReviewController::class, 'index'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/direct-connector-reviews', [DirectConnectorReviewController::class, 'create'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}');
Route::get('/companies/{company}/chargers/{charger}/configuration-reads', [ChargerConfigurationController::class, 'index']);
Route::post('/companies/{company}/chargers/{charger}/configuration-reads', [ChargerConfigurationController::class, 'create']);
Route::post('/companies/{company}/chargers/{charger}/configuration-reads/{operation}/observe', [ChargerConfigurationController::class, 'observe'])->where('operation', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/fault-alerts/inspect', [ChargerDiagnosticsController::class, 'inspect']);
Route::get('/companies/{company}/chargers/{charger}/fault-alerts', [ChargerDiagnosticsController::class, 'alerts']);
Route::patch('/companies/{company}/chargers/{charger}/fault-alerts/{alert}/acknowledge', [ChargerDiagnosticsController::class, 'acknowledge'])->where('alert', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/admission', [ChargerAdmissionController::class, 'configure']);
Route::post('/companies/{company}/chargers/{charger}/admission/credential', [ChargerAdmissionController::class, 'credential']);
Route::delete('/companies/{company}/chargers/{charger}/admission/credential', [ChargerAdmissionController::class, 'revoke']);

Route::get('/companies/{company}/chargers/{charger}/admission/events', [ChargerAdmissionController::class, 'events']);

Route::get('/companies/{company}/chargers/{charger}/reset-operations', [ChargerResetController::class, 'index']);
Route::get('/companies/{company}/chargers/{charger}/availability-operations', [ChargerAvailabilityController::class, 'index'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/availability-operations', [ChargerAvailabilityController::class, 'create'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/availability-operations/{operation}/observe', [ChargerAvailabilityController::class, 'observe'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}')->where('operation', '[0-9]{1,18}');
Route::post('/companies/{company}/chargers/{charger}/reset-operations', [ChargerResetController::class, 'create']);
Route::post('/companies/{company}/chargers/{charger}/reset-operations/{operation}/review', [ChargerResetController::class, 'review'])->where('operation', '[0-9]{1,18}');

Route::get('/companies/{company}/firmware-releases', [ChargerFirmwareController::class, 'releases']);
Route::post('/companies/{company}/firmware-releases', [ChargerFirmwareController::class, 'approve']);
Route::delete('/companies/{company}/firmware-releases/{release}', [ChargerFirmwareController::class, 'revoke'])->where('release', '[0-9]{1,18}');
Route::get('/companies/{company}/chargers/{charger}/firmware-compatibility', [ChargerFirmwareController::class, 'compatibility'])->where('company', '[0-9]{1,18}')->where('charger', '[0-9]{1,18}');
Route::get('/companies/{company}/chargers/{charger}/firmware-operations', [ChargerFirmwareController::class, 'operations']);
Route::post('/companies/{company}/chargers/{charger}/firmware-operations', [ChargerFirmwareController::class, 'deploy']);
Route::post('/companies/{company}/chargers/{charger}/firmware-operations/{operation}/review', [ChargerFirmwareController::class, 'review'])->where('operation', '[0-9]{1,18}');

Route::post('/companies/{company}/chargers/{charger}/firmware-operations/{operation}/cancel', [ChargerFirmwareController::class, 'cancel'])->where('operation', '[0-9]{1,18}');

Route::get('/companies/{company}/chargers/{charger}/repair-orders', [ChargingRepairController::class, 'index']);
Route::post('/companies/{company}/chargers/{charger}/repair-orders', [ChargingRepairController::class, 'save']);
Route::get('/companies/{company}/chargers/{charger}/repair-orders/{order}/history', [ChargingRepairController::class, 'history'])->where('order', '[0-9]{1,18}');

Route::get('/companies/{company}/chargers/{charger}/diagnostic-logs', [ChargerDiagnosticLogController::class, 'index']);
Route::post('/companies/{company}/chargers/{charger}/diagnostic-logs', [ChargerDiagnosticLogController::class, 'create']);
Route::post('/companies/{company}/chargers/{charger}/diagnostic-logs/{operation}/observe', [ChargerDiagnosticLogController::class, 'observe'])->where('operation', '[0-9]{1,18}');
Route::get('/companies/{company}/chargers/{charger}/diagnostic-logs/{operation}/download', [ChargerDiagnosticLogController::class, 'download'])->where('operation', '[0-9]{1,18}');
Route::delete('/companies/{company}/chargers/{charger}/diagnostic-logs/{operation}', [ChargerDiagnosticLogController::class, 'cancel'])->where('operation', '[0-9]{1,18}');

Route::get('/companies/{company}/operational-analytics', [OperationalAnalyticsController::class, 'show']);
Route::get('/companies/{company}/operational-analytics/export', [OperationalAnalyticsController::class, 'export']);
Route::get('/companies/{company}/operational-analytics/pdf', [OperationalAnalyticsController::class, 'pdf']);

Route::get('/companies/{company}/chargers/{charger}/admission/certificates', [ChargerCertificateController::class, 'index']);
Route::post('/companies/{company}/chargers/{charger}/admission/certificates/resolve', [ChargerCertificateController::class, 'resolve']);
Route::post('/companies/{company}/chargers/{charger}/admission/certificates/{action}', [ChargerCertificateController::class, 'apply'])->whereIn('action', ['enroll', 'revoke']);
