<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AI\AiCostAlertController;
use App\Http\Controllers\AI\AiCostController;
use App\Http\Controllers\AI\AiDailyReportController;
use App\Http\Controllers\AI\AiExecutiveDashboardController;
use App\Http\Controllers\AI\DailyDocumentController;
use App\Http\Controllers\AI\WorkReportAnalysisController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Crm\CrmController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardWeeklyReportingController;
use App\Http\Controllers\Integrations\FacebookAnalyticsController;
use App\Http\Controllers\Integrations\FacebookMonthlyReportController;
use App\Http\Controllers\Integrations\IntegrationController;
use App\Http\Controllers\Integrations\MailController;
use App\Http\Controllers\Integrations\ReportAutomationMonitorController;
use App\Http\Controllers\Integrations\SocialMetricsController;
use App\Http\Controllers\NavigationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReportHolidayController;
use App\Http\Controllers\Reports\AssignedReportTasksController;
use App\Http\Controllers\Reports\CustomerCareController;
use App\Http\Controllers\Reports\MakeupReportController;
use App\Http\Controllers\Reports\PersonalReportController;
use App\Http\Controllers\Reports\PersonalWeeklyReportController;
use App\Http\Controllers\Reports\ReportCommentController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Reports\ReportFacebookPostsController;
use App\Http\Controllers\Reports\ReportLinkCheckController;
use App\Http\Controllers\Reports\ReportMailController;
use App\Http\Controllers\Reports\ReportNotificationController;
use App\Http\Controllers\Reports\ReportReferenceController;
use App\Http\Controllers\Reports\TaskProgressReconciliationController;
use App\Http\Controllers\Reports\TodayReportController;
use App\Http\Controllers\Spa\SpaBookingController;
use App\Http\Controllers\Spa\SpaCatalogController;
use App\Http\Controllers\Tasks\TaskController;
use App\Http\Controllers\UserManagement\ReferenceController;
use App\Http\Controllers\UserManagement\UserController;
use App\Http\Controllers\WebsiteLeads\WebsiteLeadController;
use App\Http\Controllers\WebsiteLeads\WordPressLeadController;
use App\Http\Controllers\WeeklyPlanning\GoogleDocsEmployeeMappingController;
use App\Http\Controllers\WeeklyPlanning\GoogleDocsFolderRegistryController;
use App\Http\Controllers\WeeklyPlanning\GoogleDocsPreviewController;
use App\Http\Controllers\WeeklyPlanning\GoogleDocsSourceController;
use App\Http\Controllers\WeeklyPlanning\WeeklyPlanController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\AuthenticateWordPressLead;
use App\Http\Middleware\EnsureAiReportManager;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'kps-backend',
    ]);
});

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:6,1');

    Route::get('/me', [AuthenticatedSessionController::class, 'show'])
        ->middleware(['auth:sanctum', 'active_kps_membership']);

    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:sanctum');
});

// Google callback uses one-time server-side state, not a browser session cookie.
Route::prefix('inbound/wordpress')->middleware([AuthenticateWordPressLead::class, 'throttle:60,1,wordpress-ingress'])->group(function (): void {
    Route::post('/status', [WordPressLeadController::class, 'status']);
    Route::post('/configure', [WordPressLeadController::class, 'configure']);
    Route::post('/consultations', [WordPressLeadController::class, 'receive']);
    Route::post('/receipts', [WordPressLeadController::class, 'receipts']);
    Route::post('/process', [WordPressLeadController::class, 'process'])->middleware('throttle:6,1,wordpress-mail-process');
});

Route::get('/integrations/mail/google/callback', [MailController::class, 'callback'])->middleware('throttle:20,1,mail-callback');

Route::middleware(['auth:sanctum', 'active_kps_membership'])->group(function () {
    Route::prefix('website-leads')->group(function (): void {
        Route::get('/capabilities', [WebsiteLeadController::class, 'capabilities']);
        Route::get('/', [WebsiteLeadController::class, 'index'])->middleware('throttle:60,1,website-leads-read');
        Route::get('/{id}', [WebsiteLeadController::class, 'show'])->whereNumber('id');
        Route::patch('/{id}', [WebsiteLeadController::class, 'update'])->whereNumber('id')->middleware('throttle:30,1,website-leads-write');
        Route::post('/{id}/customer', [WebsiteLeadController::class, 'customer'])->whereNumber('id')->middleware('throttle:30,1,website-leads-write');
    });
    Route::prefix('integrations/mail')->group(function (): void {
        Route::get('/capabilities', [MailController::class, 'capabilities']);
        Route::get('/automation', [ReportAutomationMonitorController::class, 'index'])->middleware('throttle:30,1,report-automation-monitor');
        Route::get('/automation/{id}/recipients', [ReportAutomationMonitorController::class, 'recipients'])->whereNumber('id')->middleware('throttle:60,1,report-automation-monitor-recipients');
        Route::get('/', [MailController::class, 'show']);
        Route::get('/recipients', [MailController::class, 'recipients']);
        Route::get('/reminder-tests/preview', [MailController::class, 'reminderTestPreview'])->middleware('throttle:30,1,reminder-test-preview');
        Route::post('/reminder-tests', [MailController::class, 'sendReminderTest'])->middleware('throttle:6,1,reminder-test-send');
        Route::get('/reminder-tests/{key}', [MailController::class, 'reminderTestStatus'])->whereUuid('key')->middleware('throttle:60,1,reminder-test-status');
        Route::post('/reminder-tests/{id}/process', [MailController::class, 'processReminderTest'])->whereUuid('id')->middleware('throttle:30,1,reminder-test-process');
        Route::post('/connect', [MailController::class, 'connect'])->middleware('throttle:3,1,mail-connect');
        Route::delete('/connection', [MailController::class, 'disconnect'])->middleware('throttle:3,1,mail-disconnect');
        Route::post('/test', [MailController::class, 'sendTest'])->middleware('throttle:3,1,mail-test');
        Route::post('/tests', [MailController::class, 'queueTests'])->middleware('throttle:6,1,mail-test-batch');
        Route::post('/tests/{id}/process', [MailController::class, 'processTest'])->whereUuid('id')->middleware('throttle:60,1,mail-test-process');
        Route::post('/messages/status', [MailController::class, 'messageStatuses'])->middleware('throttle:60,1,mail-status');
        Route::get('/messages/{id}/content', [MailController::class, 'messageContent'])->whereUuid('id')->middleware('throttle:30,1,mail-content');
        Route::post('/messages/preview', [MailController::class, 'previewMessage'])->middleware('throttle:30,1,mail-compose-preview');
        Route::post('/messages', [MailController::class, 'queueMessages'])->middleware('throttle:6,1,mail-compose-batch');
        Route::post('/messages/{id}/process', [MailController::class, 'processMessage'])->whereUuid('id')->middleware('throttle:60,1,mail-compose-process');
    });
    Route::prefix('account')->group(function () {
        Route::get('/report-mail', [ReportMailController::class, 'show'])->middleware('permission:reports.view');
        Route::post('/report-mail/verification', [ReportMailController::class, 'requestVerification'])
            ->middleware(['permission:reports.view', 'throttle:3,1,report-mail-verification', 'throttle:6,60,report-mail-verification-hour']);
        Route::post('/report-mail/confirm', [ReportMailController::class, 'confirm'])->middleware(['permission:reports.view', 'throttle:6,1,report-mail-confirm']);
        Route::patch('/report-mail', [ReportMailController::class, 'update'])->middleware(['permission:reports.view', 'throttle:10,1,report-mail-preferences']);
        Route::patch('/profile', [AccountController::class, 'updateProfile']);
        Route::patch('/password', [AccountController::class, 'updatePassword'])
            ->middleware('throttle:6,1,account-password');
        Route::patch('/email', [AccountController::class, 'updateEmail'])
            ->middleware(['throttle:3,1,account-email', 'throttle:12,60,account-email-hour']);
    });

    Route::get('/navigation', NavigationController::class);
    Route::get('/assistant', AssistantController::class)
        ->middleware(['permission:ai.assistant.use', 'throttle:60,1,kps-assistant']);
    Route::post('/assistant/feedback', [AssistantController::class, 'feedback'])
        ->middleware(['permission:ai.assistant.use', 'throttle:15,1,kps-assistant-feedback']);
    Route::post('/assistant/{action}', [AssistantController::class, 'ai'])
        ->whereIn('action', ['intent', 'preview', 'draft', 'verify'])
        ->middleware(['permission:ai.assistant.use', 'throttle:30,1,kps-assistant-ai']);
    Route::get('/integrations/mail/personal-weekly-recipients', [ReportMailController::class, 'recipients']);
    Route::get('/workspaces', WorkspaceController::class);
    Route::prefix('crm')->middleware('permission:customers.view')->group(function (): void {
        Route::get('/capabilities', [CrmController::class, 'capabilities'])->middleware('throttle:60,1,crm-read');
        Route::get('/customers', [CrmController::class, 'index'])->middleware('throttle:120,1,crm-read');
        Route::get('/customers/{id}', [CrmController::class, 'show'])->whereNumber('id')->middleware('throttle:120,1,crm-read');
        Route::post('/customers', [CrmController::class, 'store'])->middleware(['permission:customers.create', 'throttle:30,1,crm-write']);
        Route::post('/customers/{id}/activities', [CrmController::class, 'record'])->whereNumber('id')
            ->middleware(['permission:customers.update', 'throttle:60,1,crm-write']);
        Route::patch('/customers/{id}/opportunities/{opportunity}', [CrmController::class, 'stage'])->whereNumber(['id', 'opportunity'])
            ->middleware(['permission:customers.update', 'throttle:30,1,crm-write']);
        Route::get('/assignees', [CrmController::class, 'assignees'])->middleware(['permission:customers.assign', 'throttle:60,1,crm-read']);
        Route::patch('/customers/{id}/assignment', [CrmController::class, 'assign'])->whereNumber('id')
            ->middleware(['permission:customers.assign', 'throttle:30,1,crm-write']);
        Route::get('/report-draft', [CrmController::class, 'reportDraft'])
            ->middleware(['report_participant', 'permission:reports.create', 'throttle:60,1,crm-report']);
    });
    Route::get('/spa/catalog/status', [SpaCatalogController::class, 'status'])
        ->middleware(['permission:spa.services.manage', 'throttle:60,1,spa-catalog-status']);
    Route::prefix('spa/catalog')->middleware('permission:spa.services.manage,organization')->group(function (): void {
        Route::get('/', [SpaCatalogController::class, 'index'])->middleware('throttle:120,1,spa-catalog-read');
        Route::post('/', [SpaCatalogController::class, 'store'])->middleware('throttle:30,1,spa-catalog-write');
        Route::patch('/{id}', [SpaCatalogController::class, 'update'])->whereUuid('id')->middleware('throttle:30,1,spa-catalog-write');
    });
    Route::prefix('spa/bookings')->group(function (): void {
        Route::get('/capabilities', [SpaBookingController::class, 'capabilities'])->middleware('throttle:60,1,spa-booking-capabilities');
        Route::get('/customers', [SpaBookingController::class, 'customers'])->middleware('throttle:120,1,spa-booking-read');
        Route::post('/customers/lookup', [SpaBookingController::class, 'lookup'])->middleware('throttle:60,1,spa-booking-lookup');
        Route::post('/customers', [SpaBookingController::class, 'createCustomer'])->middleware('throttle:30,1,spa-booking-write');
        Route::patch('/customers/{id}', [SpaBookingController::class, 'updateCustomer'])->whereUuid('id')->middleware('throttle:30,1,spa-booking-write');
        Route::get('/services', [SpaBookingController::class, 'services'])->middleware('throttle:120,1,spa-booking-read');
        Route::get('/appointments', [SpaBookingController::class, 'appointments'])->middleware('throttle:120,1,spa-booking-read');
        Route::get('/appointments/{id}', [SpaBookingController::class, 'appointment'])->whereUuid('id')->middleware('throttle:120,1,spa-booking-read');
        Route::post('/appointments', [SpaBookingController::class, 'createAppointment'])->middleware('throttle:30,1,spa-booking-write');
        Route::patch('/appointments/{id}/reschedule', [SpaBookingController::class, 'reschedule'])->whereUuid('id')->middleware('throttle:30,1,spa-booking-write');
        Route::post('/appointments/{id}/cancel', [SpaBookingController::class, 'cancel'])->whereUuid('id')->middleware('throttle:30,1,spa-booking-write');
    });
    Route::get('/reports/my-summary', PersonalReportController::class)
        ->middleware('permission:reports.view');
    Route::get('/reports/my-summary/periods', [PersonalReportController::class, 'periods'])
        ->middleware('permission:reports.view');
    Route::get('/reports/my-summary/word', [PersonalReportController::class, 'export'])
        ->middleware('permission:reports.view');
    Route::get('/reports/my-weekly-summary', PersonalWeeklyReportController::class)
        ->middleware('permission:reports.view');
    Route::get('/reports/my-weekly-summary/word', [PersonalWeeklyReportController::class, 'export'])
        ->middleware('permission:reports.view');
    Route::get('/reports/my-weekly-summary/periods', [PersonalWeeklyReportController::class, 'periods'])
        ->middleware('permission:reports.view');
    Route::prefix('social-analytics/facebook')->group(function (): void {
        Route::get('/pages', [FacebookAnalyticsController::class, 'pages'])->middleware('throttle:60,1,fb-analytics-pages');
        Route::get('/{id}', [FacebookAnalyticsController::class, 'show'])->whereNumber('id')->middleware('throttle:60,1,fb-analytics-read');
        Route::get('/{id}/monthly-report', [FacebookMonthlyReportController::class, 'show'])->whereNumber('id')->middleware('throttle:20,1,fb-monthly-read');
        Route::post('/{id}/monthly-report', [FacebookMonthlyReportController::class, 'close'])->whereNumber('id')->middleware('throttle:5,1,fb-monthly-close');
        Route::get('/{id}/tracking', [FacebookAnalyticsController::class, 'tracking'])->whereNumber('id')->middleware('throttle:60,1,fb-tracking-read');
        Route::patch('/{id}/tracking/{externalId}', [FacebookAnalyticsController::class, 'updateTracking'])->whereNumber('id')->where('externalId', '[0-9]{1,32}_[0-9]{1,64}')->middleware('throttle:30,1,fb-tracking-write');
        Route::get('/{id}/review', [FacebookAnalyticsController::class, 'review'])->whereNumber('id')->middleware('throttle:30,1,fb-review-read');
        Route::put('/{id}/review', [FacebookAnalyticsController::class, 'saveReview'])->whereNumber('id')->middleware('throttle:10,1,fb-review-write');
        Route::get('/{id}/milestones', [FacebookAnalyticsController::class, 'milestones'])->whereNumber('id')->middleware('throttle:60,1,fb-analytics-milestones');
        Route::get('/{id}/posts/{post}', [FacebookAnalyticsController::class, 'post'])->whereNumber(['id', 'post'])->middleware('throttle:60,1,fb-analytics-post');
        Route::patch('/{id}/posts/{post}/classification', [FacebookAnalyticsController::class, 'classification'])->whereNumber(['id', 'post'])->middleware('throttle:30,1,fb-analytics-classification');
        Route::post('/{id}/sync', [FacebookAnalyticsController::class, 'sync'])->whereNumber('id')->middleware('throttle:2,1,fb-analytics-sync');
        Route::patch('/{id}/posts/{post}/topic', [FacebookAnalyticsController::class, 'topic'])->whereNumber(['id', 'post'])->middleware('throttle:30,1,fb-analytics-topic');
        Route::post('/{id}/analyses', [FacebookAnalyticsController::class, 'analyze'])->whereNumber('id')->middleware('throttle:2,1,fb-analytics-ai');
    });

    Route::prefix('integrations')->middleware('permission:integrations.view')->group(function (): void {
        Route::get('/{id}/social', [SocialMetricsController::class, 'show'])->whereNumber('id')->middleware('permission:reports.view');
        Route::post('/{id}/social/connect', [SocialMetricsController::class, 'connect'])->whereNumber('id')->middleware(['permission:integrations.manage', 'permission:reports.view', 'throttle:3,1']);
        Route::delete('/{id}/social/connect', [SocialMetricsController::class, 'disconnect'])->whereNumber('id')->middleware('permission:integrations.manage');
        Route::post('/{id}/social/sync', [SocialMetricsController::class, 'sync'])->whereNumber('id')->middleware(['permission:integrations.manage', 'permission:reports.view', 'throttle:2,1']);

        Route::get('/', [IntegrationController::class, 'index']);
        Route::get('/references', [IntegrationController::class, 'references']);
        Route::get('/{id}', [IntegrationController::class, 'show'])->whereNumber('id');
        Route::post('/', [IntegrationController::class, 'store'])->middleware(['permission:integrations.manage', 'throttle:30,1']);
        Route::patch('/{id}', [IntegrationController::class, 'update'])->whereNumber('id')->middleware(['permission:integrations.manage', 'throttle:30,1']);
        Route::delete('/{id}', [IntegrationController::class, 'destroy'])->whereNumber('id')->middleware(['permission:integrations.manage', 'throttle:30,1']);
    });

    Route::prefix('settings/report-holidays')->middleware('permission:settings.view')->group(function (): void {
        Route::get('/', [ReportHolidayController::class, 'index']);
        Route::post('/', [ReportHolidayController::class, 'store'])->middleware(['permission:report_holidays.manage', 'throttle:30,1']);
        Route::patch('/{id}', [ReportHolidayController::class, 'update'])->whereNumber('id')->middleware(['permission:report_holidays.manage', 'throttle:30,1']);
        Route::delete('/{id}', [ReportHolidayController::class, 'destroy'])->whereNumber('id')->middleware(['permission:report_holidays.manage', 'throttle:30,1']);
    });

    Route::get('/dashboard', DashboardController::class)
        ->middleware('permission:dashboard.view');

    Route::get('/dashboard/weekly-reporting', DashboardWeeklyReportingController::class)
        ->middleware('permission:dashboard.view,organization');

    Route::get('/reports/facebook-pages', [ReportFacebookPostsController::class, 'pages'])
        ->middleware(['report_participant', 'permission:reports.create', 'throttle:60,1,report-facebook-pages']);
    Route::get('/reports/facebook-posts', ReportFacebookPostsController::class)
        ->middleware(['report_participant', 'permission:reports.create', 'throttle:20,1,report-facebook-posts']);
    Route::post('/reports/check-links', ReportLinkCheckController::class)
        ->middleware(['report_participant', 'permission:reports.create', 'throttle:20,1,report-link-check']);
    Route::get('/reports/today', TodayReportController::class);
    Route::get('/reports/makeup', [MakeupReportController::class, 'options'])->middleware(['report_participant', 'permission:reports.create']);
    Route::get('/reports/makeup/state', [MakeupReportController::class, 'state'])->middleware(['report_participant', 'permission:reports.create']);
    Route::post('/reports/makeup', [MakeupReportController::class, 'store'])->middleware(['report_participant', 'permission:reports.create']);
    Route::get('/reports/assigned-tasks', [AssignedReportTasksController::class, 'index'])
        ->middleware(['permission:reports.create', 'permission:tasks.view']);
    Route::get('/reports/references', ReportReferenceController::class)
        ->middleware('permission:reports.view');
    Route::get('/reports', [ReportController::class, 'index'])
        ->middleware('permission:reports.view');
    Route::post('/reports', [ReportController::class, 'store'])
        ->middleware(['report_participant', 'permission:reports.create']);
    Route::post('/reports/{id}/comments', [ReportCommentController::class, 'store'])
        ->whereNumber('id')
        ->middleware(['permission:reports.view', 'permission:reports.comment']);
    Route::patch('/reports/{id}/notifications/read', [ReportNotificationController::class, 'update'])
        ->whereNumber('id');
    Route::get('/reports/{id}', [ReportController::class, 'show'])
        ->whereNumber('id')
        ->middleware('permission:reports.view');
    Route::patch('/reports/{id}/locked-amendment', [ReportController::class, 'amendLocked'])
        ->whereNumber('id')
        ->middleware(['permission:reports.view', 'throttle:20,1,locked-report-amendment']);
    Route::patch('/reports/{id}', [ReportController::class, 'update'])
        ->whereNumber('id')
        ->middleware(['report_participant', 'permission:reports.create']);

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'read'])
        ->whereNumber('id');

    Route::get('/tasks/references', [TaskController::class, 'references'])
        ->middleware('permission:tasks.view');
    Route::get('/tasks', [TaskController::class, 'index'])
        ->middleware('permission:tasks.view');
    Route::post('/tasks', [TaskController::class, 'store'])
        ->middleware('permission:tasks.manage');
    Route::patch('/tasks/{id}/status', [TaskController::class, 'updateStatus'])
        ->whereNumber('id')
        ->middleware('permission:tasks.view');
    Route::get('/tasks/{id}/care-customers', [CustomerCareController::class, 'index'])
        ->whereNumber('id')->middleware(['permission:tasks.view', 'permission:reports.create', 'throttle:60,1']);
    Route::get('/tasks/{id}/care-services', [CustomerCareController::class, 'services'])
        ->whereNumber('id')->middleware(['permission:tasks.view', 'permission:reports.create', 'throttle:60,1']);
    Route::post('/tasks/{id}/care-attachments', [CustomerCareController::class, 'upload'])
        ->whereNumber('id')->middleware(['permission:tasks.view', 'permission:reports.create', 'throttle:20,1']);
    Route::get('/tasks/{id}/care-attachments/{file}', [CustomerCareController::class, 'download'])
        ->whereNumber('id')->whereNumber('file')->middleware('permission:tasks.view');
    Route::get('/tasks/{id}/progress/reconciliation', [TaskProgressReconciliationController::class, 'index'])
        ->whereNumber('id')->middleware(['permission:tasks.view', 'permission:reports.view']);
    Route::post('/tasks/{id}/progress/reconciliation', [TaskProgressReconciliationController::class, 'store'])
        ->whereNumber('id')->middleware(['permission:tasks.view', 'permission:reports.view', 'throttle:20,1']);
    Route::get('/tasks/{id}/progress', [AssignedReportTasksController::class, 'history'])
        ->whereNumber('id')->middleware('permission:tasks.view');
    Route::get('/tasks/{id}', [TaskController::class, 'show'])
        ->whereNumber('id')
        ->middleware('permission:tasks.view');
    Route::patch('/tasks/{id}', [TaskController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:tasks.manage');

    Route::prefix('weekly-plans')->group(function (): void {
        Route::post('/google-docs/preview', GoogleDocsPreviewController::class)
            ->middleware([
                'permission:weekly_plans.manage_draft,organization',
                'throttle:google-docs-preview',
            ]);
        Route::post('/google-docs/import', GoogleDocsSourceController::class)
            ->middleware([
                'permission:weekly_plans.manage_draft,organization',
                'throttle:google-docs-preview',
            ]);
        Route::put('/google-docs/folder', [GoogleDocsFolderRegistryController::class, 'update'])
            ->middleware('permission:weekly_plans.google_docs.configure,organization');
        Route::delete('/google-docs/folder', [GoogleDocsFolderRegistryController::class, 'destroy'])
            ->middleware('permission:weekly_plans.google_docs.configure,organization');
        Route::get('/references', [WeeklyPlanController::class, 'references'])
            ->middleware('permission:weekly_plans.view,organization');
        Route::get('/template', [WeeklyPlanController::class, 'template'])
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::get('/', [WeeklyPlanController::class, 'index'])
            ->middleware('permission:weekly_plans.view,organization');
        Route::post('/import', [WeeklyPlanController::class, 'import'])
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::get('/{id}/google-docs/employee-mappings', [GoogleDocsEmployeeMappingController::class, 'index'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.view,organization');
        Route::put('/{id}/google-docs/employee-mappings', [GoogleDocsEmployeeMappingController::class, 'update'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::put('/{id}/google-docs/employee-mappings/batch', [GoogleDocsEmployeeMappingController::class, 'updateBatch'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::get('/{id}', [WeeklyPlanController::class, 'show'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.view,organization');
        Route::delete('/{id}', [WeeklyPlanController::class, 'destroy'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/reset', [WeeklyPlanController::class, 'reset'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/reparse', [WeeklyPlanController::class, 'reparse'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/source/extract', [WeeklyPlanController::class, 'extractSource'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/source/replace', [WeeklyPlanController::class, 'replaceSource'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::patch('/{id}/source/group', [WeeklyPlanController::class, 'assignSourceGroup'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/source/apply', [WeeklyPlanController::class, 'applySourceEntries'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/source/ai-extract', [WeeklyPlanController::class, 'extractSourceWithAi'])
            ->whereNumber('id')
            ->middleware([
                'permission:weekly_plans.manage_draft,organization',
                'throttle:2,1',
            ]);
        Route::post('/{id}/entries', [WeeklyPlanController::class, 'storeEntry'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::patch('/{id}/entries/{entryId}', [WeeklyPlanController::class, 'updateEntry'])
            ->whereNumber('id')->whereNumber('entryId')
            ->middleware('permission:weekly_plans.view,organization');
        Route::delete('/{id}/entries/{entryId}', [WeeklyPlanController::class, 'destroyEntry'])
            ->whereNumber('id')->whereNumber('entryId')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/submit', [WeeklyPlanController::class, 'submit'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.submit,organization');
        Route::put('/{id}/v3-roster', [WeeklyPlanController::class, 'updateV3Roster'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/analyze', [WeeklyPlanController::class, 'analyze'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{id}/employee-reviews', [WeeklyPlanController::class, 'reviewEmployee'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.review,organization');
        Route::post('/{id}/review-decisions/{assigneeId}', [WeeklyPlanController::class, 'decideReview'])
            ->whereNumber('id')->whereNumber('assigneeId');
        Route::post('/{plan}/assistant-review-batches', [WeeklyPlanController::class, 'confirmV3AssistantBatch'])
            ->whereNumber('plan')
            ->middleware('permission:weekly_plans.assistant_review,organization');
        Route::post('/{plan}/owner-review-batches', [WeeklyPlanController::class, 'confirmV3OwnerBatch'])
            ->whereNumber('plan')
            ->middleware('permission:weekly_plans.review,organization');
        Route::post('/{plan}/v3-corrections/{assignee}/entries', [WeeklyPlanController::class, 'storeV3CorrectionEntry'])
            ->whereNumber('plan')->whereNumber('assignee')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::patch('/{plan}/v3-corrections/{assignee}/entries/{entry}', [WeeklyPlanController::class, 'updateV3CorrectionEntry'])
            ->whereNumber('plan')->whereNumber('assignee')->whereNumber('entry')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::delete('/{plan}/v3-corrections/{assignee}/entries/{entry}', [WeeklyPlanController::class, 'destroyV3CorrectionEntry'])
            ->whereNumber('plan')->whereNumber('assignee')->whereNumber('entry')
            ->middleware('permission:weekly_plans.manage_draft,organization');
        Route::post('/{plan}/correction-batches', [WeeklyPlanController::class, 'confirmV3CorrectionBatch'])
            ->whereNumber('plan')
            ->middleware('permission:weekly_plans.submit,organization');
        Route::post('/{id}/finalize-assistant-review', [WeeklyPlanController::class, 'finalizeAssistantReview'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.assistant_review,organization');
        Route::post('/{id}/approve', [WeeklyPlanController::class, 'approve'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.approve,organization');
        Route::post('/{id}/publish', [WeeklyPlanController::class, 'publish'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.publish,organization');
        Route::post('/{id}/approve-and-publish', [WeeklyPlanController::class, 'approveAndPublish'])
            ->whereNumber('id')
            ->middleware([
                'permission:weekly_plans.approve,organization',
                'permission:weekly_plans.publish,organization',
            ]);
        Route::post('/{id}/comments', [WeeklyPlanController::class, 'comment'])
            ->whereNumber('id')
            ->middleware('permission:weekly_plans.view,organization');
        Route::patch('/{id}/suggestions/{suggestionId}', [WeeklyPlanController::class, 'decideSuggestion'])
            ->whereNumber('id')->whereNumber('suggestionId')
            ->middleware('permission:weekly_plans.manage_draft,organization');
    });

    Route::prefix('ai/cost-alerts')->middleware([EnsureAiReportManager::class, 'permission:ai.insights.view', 'permission:reports.view,organization'])->group(function (): void {
        Route::get('/', [AiCostAlertController::class, 'show']);
        Route::get('/wallet-history', [AiCostAlertController::class, 'walletHistory']);
        Route::post('/wallet-transactions', [AiCostAlertController::class, 'walletTransaction'])->middleware('throttle:10,1,ai-cost-checkpoint');
        Route::patch('/', [AiCostAlertController::class, 'update'])->middleware('throttle:10,1,ai-cost-alert-settings');
        Route::post('/checkpoints', [AiCostAlertController::class, 'checkpoint'])->middleware('throttle:10,1,ai-cost-checkpoint');
    });

    Route::get('/ai/costs', AiCostController::class)
        ->middleware([EnsureAiReportManager::class, 'permission:ai.insights.view', 'permission:reports.view,organization']);

    Route::get('/ai/executive-dashboard', AiExecutiveDashboardController::class)
        ->middleware([
            'permission:ai.dashboard.view,organization',
            'permission:reports.view,organization',
        ]);

    Route::prefix('ai/work-report-analyses')
        ->middleware([EnsureAiReportManager::class, 'permission:ai.insights.view', 'permission:reports.view'])
        ->group(function (): void {
            Route::get('/preview', [WorkReportAnalysisController::class, 'preview']);
            Route::get('/history', [WorkReportAnalysisController::class, 'history']);
            Route::get('/regenerations/{key}', [WorkReportAnalysisController::class, 'regeneration'])->whereUuid('key');
            Route::post('/', [WorkReportAnalysisController::class, 'store'])->middleware('throttle:4,1');
            Route::get('/{id}', [WorkReportAnalysisController::class, 'show'])->whereNumber('id');
            Route::get('/{id}/word', [WorkReportAnalysisController::class, 'export'])->whereNumber('id');
            Route::get('/{id}/sources', [WorkReportAnalysisController::class, 'sources'])->whereNumber('id');
            Route::post('/{id}/retry-interrupted', [WorkReportAnalysisController::class, 'retryInterrupted'])->whereNumber('id')->middleware('throttle:4,1');
            Route::post('/{id}/retry', [WorkReportAnalysisController::class, 'retry'])->whereNumber('id')->middleware('throttle:4,1');
            Route::post('/{id}/regenerate', [WorkReportAnalysisController::class, 'regenerate'])->whereNumber('id')->middleware('throttle:4,1');
        });

    Route::prefix('ai/daily-documents')->middleware([EnsureAiReportManager::class, 'permission:ai.insights.view', 'permission:reports.view'])->group(function (): void {
        Route::get('/', [DailyDocumentController::class, 'index']);
        Route::post('/batch', [DailyDocumentController::class, 'batch'])->middleware('throttle:4,1');
        Route::post('/recover-budget', [DailyDocumentController::class, 'recoverBudget'])->middleware('throttle:4,1');
        Route::post('/reports/{report}', [DailyDocumentController::class, 'store'])->whereNumber('report')->middleware('throttle:4,1');
        Route::get('/{document}', [DailyDocumentController::class, 'show'])->whereNumber('document');
        Route::post('/{document}/retry', [DailyDocumentController::class, 'retry'])->whereNumber('document')->middleware('throttle:4,1');
    });

    // AI Daily Report V1: same Sanctum membership + backend permission boundaries.
    Route::prefix('ai/daily-reports')
        ->middleware([EnsureAiReportManager::class, 'permission:ai.insights.view', 'permission:reports.view'])
        ->group(function (): void {
            Route::get('/', [AiDailyReportController::class, 'index']);
            Route::get('/available-dates', [AiDailyReportController::class, 'availableDates']);
            Route::get('/summary', [AiDailyReportController::class, 'summary']);
            Route::get('/history', [AiDailyReportController::class, 'history']);
            Route::post('/', [AiDailyReportController::class, 'store'])->middleware('throttle:4,1');
            Route::get('/{id}', [AiDailyReportController::class, 'show'])->whereNumber('id');
        });

    Route::get('/users', [UserController::class, 'index'])
        ->middleware('permission:users.view,organization');
    Route::post('/users', [UserController::class, 'store'])
        ->middleware([
            'permission:users.create,organization',
            'permission:users.assign_role,organization',
        ]);
    Route::get('/users/{id}', [UserController::class, 'show'])
        ->whereNumber('id')
        ->middleware('permission:users.view,organization');
    Route::patch('/users/{id}', [UserController::class, 'update'])
        ->whereNumber('id')
        ->middleware('permission:users.update,organization');
    Route::patch('/users/{id}/role', [UserController::class, 'updateRole'])
        ->whereNumber('id')
        ->middleware('permission:users.assign_role,organization');
    Route::patch('/users/{id}/status', [UserController::class, 'updateStatus'])
        ->whereNumber('id')
        ->middleware('permission:users.disable,organization');

    Route::prefix('reference')->middleware('permission:users.view,organization')->group(function () {
        Route::get('/roles', [ReferenceController::class, 'roles']);
        Route::get('/departments', [ReferenceController::class, 'departments']);
        Route::get('/locations', [ReferenceController::class, 'locations']);
    });
});
