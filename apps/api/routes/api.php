<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterCustomerController;
use App\Http\Controllers\Auth\RegisterTenantController;
use App\Http\Controllers\Auth\SubscriptionController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Api\TypeDocumentController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\PortalQuoteController;
use App\Http\Controllers\Api\PortalShopController;
use App\Http\Controllers\Api\AccessController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\ServiceCategoryController;
use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\Api\SaaSPlanController;
use App\Http\Controllers\Api\TenantContactController;
use App\Http\Controllers\Api\ProfessionalController;
use App\Http\Controllers\Api\ProfessionalScheduleController;
use App\Http\Controllers\Api\ProfessionalSignatureController;
use App\Http\Controllers\Api\AvailabilityBlockController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\CashController;
use App\Http\Controllers\Api\CouponController;
use App\Http\Controllers\Api\AppointmentSaleController;
use App\Http\Controllers\Api\SalesController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\MembershipController;
use App\Http\Controllers\Api\PackageController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\DataExportController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\LoyaltyController;
use App\Http\Controllers\Api\QuoteController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\AppointmentController;
use App\Http\Controllers\Api\RecordTemplateController;
use App\Http\Controllers\Api\CareRecordController;
use App\Http\Controllers\Api\PortalController;
use App\Http\Controllers\Api\RecallController;
use App\Http\Controllers\Api\WaitlistController;
use App\Http\Controllers\Api\WalkinController;
use App\Http\Controllers\Api\AutomationController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\StatusController;
use App\Http\Controllers\Api\SpecialtyController;
use App\Http\Controllers\Api\CustomerBoardController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\CustomerDependentController;
use App\Http\Controllers\Api\TenantSettingController;
use App\Http\Controllers\Api\TenantSubscriptionController;
use App\Http\Controllers\Api\ImpersonationController;
use App\Http\Controllers\Api\BusinessTypeController;
use App\Http\Controllers\Api\PlatformSettingController;
use App\Http\Controllers\Api\PlatformLookController;

use App\Models\BusinessType;
use App\Models\SaaSPlan;
use App\Models\SaasModule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\CurrencyController;

Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1');
Route::post('/login/verify', [LoginController::class, 'verify'])->middleware('throttle:10,1');
Route::post('/login/resend', [LoginController::class, 'resend'])->middleware('throttle:5,1');
Route::post('/password/forgot', [\App\Http\Controllers\Auth\PasswordController::class, 'forgot'])->middleware('throttle:password-forgot');
Route::get('/password/reset/{token}', [\App\Http\Controllers\Auth\PasswordController::class, 'show'])->middleware('throttle:20,1');
Route::post('/password/reset', [\App\Http\Controllers\Auth\PasswordController::class, 'reset'])->middleware('throttle:10,1');
Route::post('/register-customer', [RegisterCustomerController::class, 'register'])->middleware(['throttle:10,1', 'idempotent']);
Route::get('/signup-info/site/{slug}', [BrandingController::class, 'signupSite'])->middleware('throttle:20,1');
Route::get('/signup-info/{code}',[BrandingController::class, 'signupInfo'])->middleware('throttle:20,1');
Route::get('/register-tenant/start', [RegisterTenantController::class, 'start'])->middleware('throttle:30,1');
Route::post('/register-tenant', [RegisterTenantController::class, 'register'])->middleware(['throttle:register-tenant', 'idempotent']);

Route::get('/platform', [PlatformSettingController::class, 'publicValues']);
Route::get('/complaints-book', [\App\Http\Controllers\Api\ComplaintController::class, 'platformBook'])->middleware('throttle:30,1');
Route::post('/complaints-book', [\App\Http\Controllers\Api\ComplaintController::class, 'platformStore'])->middleware('throttle:5,1');
Route::get('/complaints-book/{code}', [\App\Http\Controllers\Api\ComplaintController::class, 'companyBook'])->middleware('throttle:30,1');
Route::post('/complaints-book/{code}', [\App\Http\Controllers\Api\ComplaintController::class, 'companyStore'])->middleware('throttle:5,1');
Route::get('/platform/files/{name}', [PlatformLookController::class, 'file'])->where('name', 'logo|logo-dark|landing|login')->middleware('throttle:120,1');

Route::get('/site/app-icon/{size}', [\App\Http\Controllers\Api\SiteImageController::class, 'appIcon'])->where('size', '192|512')->middleware('throttle:600,1,site-app-icon');
Route::get('/site/images/{file}', [\App\Http\Controllers\Api\SiteImageController::class, 'file'])->where('file', '[a-z0-9_-]+\.webp')->middleware('throttle:600,1,site-image-files');
Route::get('/pay/{token}', [PaymentController::class, 'show'])->middleware('throttle:60,1');
Route::get('/branding/{tenant}/{name}', [BrandingController::class, 'file'])->where('name', 'logo|logo-dark')->middleware('throttle:120,1');
Route::post('/pay/{token}/simulate', [PaymentController::class, 'simulate'])->middleware('throttle:20,1');
Route::get('/plan-payments/{id}', [\App\Http\Controllers\Api\BillingController::class, 'simulatedView'])->whereUuid('id')->middleware('throttle:30,1');
Route::post('/plan-payments/{id}/simulate', [\App\Http\Controllers\Api\BillingController::class, 'simulate'])->whereUuid('id')->middleware('throttle:20,1');
Route::get('/data-exports/{export}/download', [\App\Http\Controllers\Api\PlanOperationsController::class, 'download'])->whereUuid('export')->name('data-exports.download')->middleware(['signed:relative', 'throttle:20,1']);
Route::get('/invoice-files/{invoice}/{kind}', [\App\Http\Controllers\Api\InvoiceController::class, 'file'])->whereUuid('invoice')->whereIn('kind', ['pdf', 'xml', 'cdr'])->name('invoices.file')->middleware(['signed:relative', 'throttle:30,1']);
Route::get('/plan-invoice-files/{planInvoice}/{kind}', [\App\Http\Controllers\Api\InvoiceController::class, 'planFile'])->whereUuid('planInvoice')->whereIn('kind', ['pdf', 'xml', 'cdr'])->name('plan-invoices.file')->middleware(['signed:relative', 'throttle:30,1']);
Route::get('/backups/{backup}/download', [BackupController::class, 'download'])->whereUuid('backup')->name('backups.download')->middleware(['signed:relative', 'throttle:20,1']);
Route::get('/admin/backups/{backup}/download', [\App\Http\Controllers\Api\AdminBackupController::class, 'download'])->whereUuid('backup')->name('admin.backups.download')->middleware(['signed:relative', 'throttle:20,1']);
Route::get('/work-photos/{photo}/{side}/file', [\App\Http\Controllers\Api\WorkPhotoController::class, 'file'])->whereUuid('photo')->whereIn('side', ['before', 'after'])->name('work-photos.file')->middleware(['signed:relative', 'throttle:600,1,work-photos']);
Route::get('/public/work-photos/{photo}/{side}', [\App\Http\Controllers\Api\PublicSiteController::class, 'work'])->whereUuid('photo')->whereIn('side', ['before', 'after'])->middleware('throttle:600,1,public-work-photos');
Route::get('/care-record-files/{recordFile}/download', [CareRecordController::class, 'downloadFile'])->whereUuid('recordFile')->name('care-record-files.download')->middleware(['signed:relative', 'throttle:30,1']);
Route::post('/client-errors', [\App\Http\Controllers\Api\PlanOperationsController::class, 'clientError'])->middleware('throttle:30,1,client-errors');
Route::post('/pay/{token}/start', [PaymentController::class, 'start'])->middleware('throttle:20,1');
Route::post('/pay/{token}/culqi', [PaymentController::class, 'culqi'])->middleware('throttle:10,1');
Route::get('/pay/{token}/niubiz', [PaymentController::class, 'niubizForm'])->middleware('throttle:20,1');
Route::post('/pay/{token}/niubiz', [PaymentController::class, 'niubiz'])->middleware('throttle:10,1');
Route::post('/pay/{token}/voucher', [\App\Http\Controllers\Api\PaymentVoucherController::class, 'submit'])->middleware('throttle:6,1');
Route::post('/pay/{token}/check', [PaymentController::class, 'check'])->middleware('throttle:30,1');
Route::post('/pay/{token}/conversion', [\App\Http\Controllers\Api\BookingConversionController::class, 'mark'])->middleware('throttle:20,1');
Route::post('/webhooks/payments/{provider}/{owner?}', [PaymentController::class, 'webhook'])->middleware('throttle:240,1');
Route::get('/webhooks/whatsapp/{tenant}', [\App\Http\Controllers\Api\WhatsAppWebhookController::class, 'verify'])->whereUuid('tenant')->middleware('throttle:60,1');
Route::post('/webhooks/whatsapp/{tenant}', [\App\Http\Controllers\Api\WhatsAppWebhookController::class, 'receive'])->whereUuid('tenant')->middleware('throttle:600,1');
Route::get('/webhooks/meta/{tenant}', [\App\Http\Controllers\Api\MetaWebhookController::class, 'verify'])->whereUuid('tenant')->middleware('throttle:60,1');
Route::post('/webhooks/meta/{tenant}', [\App\Http\Controllers\Api\MetaWebhookController::class, 'receive'])->whereUuid('tenant')->middleware('throttle:600,1');
Route::get('/webhooks/platform/whatsapp', [\App\Http\Controllers\Api\PlatformMetaAppController::class, 'verify'])->middleware('throttle:60,1,meta-app-verify');
Route::post('/webhooks/platform/whatsapp', [\App\Http\Controllers\Api\PlatformMetaAppController::class, 'receive'])->middleware('throttle:1200,1,meta-app-webhook');
Route::get('/webhooks/platform/meta', [\App\Http\Controllers\Api\PlatformMetaWebhookController::class, 'verify'])->middleware('throttle:60,1,platform-meta-verify');
Route::post('/webhooks/platform/meta', [\App\Http\Controllers\Api\PlatformMetaWebhookController::class, 'receive'])->middleware('throttle:1200,1,platform-meta-webhook');
Route::match(['get', 'post'], '/webhooks/email/platform/{token}', [\App\Http\Controllers\Api\PlatformMailController::class, 'bounceWebhook'])->middleware('throttle:600,1');
Route::match(['get', 'post'], '/webhooks/email/{tenant}/{token}', [\App\Http\Controllers\Api\SmsSettingsController::class, 'webhook'])->middleware('throttle:600,1');
Route::post('/webhooks/inbound-mail/{token}', [\App\Http\Controllers\Api\EmailInboxController::class, 'inbound'])->middleware('throttle:600,1');
Route::get('/promotions/unsubscribe/{recipient}', [CampaignController::class, 'unsubscribeShow'])->middleware('throttle:60,1');
Route::post('/promotions/unsubscribe/{recipient}', [CampaignController::class, 'unsubscribe'])->middleware('throttle:20,1');
Route::post('/promotions/unsubscribe/{recipient}/undo', [CampaignController::class, 'resubscribe'])->middleware('throttle:20,1');
Route::get('/promotions/click/{recipient}', [CampaignController::class, 'click'])->whereUuid('recipient')->name('promotions.click')->middleware(['signed:relative', 'throttle:120,1']);
Route::get('/promotions/open/{recipient}', [CampaignController::class, 'open'])->whereUuid('recipient')->name('promotions.open')->middleware(['signed:relative', 'throttle:240,1']);
Route::prefix('/public/appointment/{token}')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\AppointmentLinkController::class, 'show'])->middleware('throttle:public-booking-read');
    Route::post('/confirm', [\App\Http\Controllers\Api\AppointmentLinkController::class, 'linkConfirm'])->middleware('throttle:public-booking-read');
    Route::post('/cancel', [\App\Http\Controllers\Api\AppointmentLinkController::class, 'linkCancel'])->middleware('throttle:public-booking-read');
});
Route::prefix('/public/booking/{slug}')->where(['slug' => '[a-z0-9-]+'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\PublicBookingController::class, 'show'])->middleware('throttle:public-booking-read');
    Route::get('/cover', [\App\Http\Controllers\Api\PublicBookingController::class, 'cover'])->middleware('throttle:public-booking-read');
    Route::get('/catalog', [\App\Http\Controllers\Api\PublicBookingController::class, 'publicCatalog'])->middleware('throttle:public-booking-read');
    Route::get('/availability', [\App\Http\Controllers\Api\PublicBookingController::class, 'publicAvailability'])->middleware('throttle:public-booking-read');
    Route::post('/appointments', [\App\Http\Controllers\Api\PublicBookingController::class, 'publicBook'])->middleware('throttle:public-booking-write');
    Route::post('/hold', [\App\Http\Controllers\Api\PublicBookingController::class, 'publicHold'])->middleware('throttle:20,1');
    Route::get('/classes', [\App\Http\Controllers\Api\PublicClassController::class, 'index'])->middleware('throttle:public-booking-read');
    Route::post('/classes/{class}/enroll', [\App\Http\Controllers\Api\PublicClassController::class, 'enroll'])->middleware('throttle:public-booking-write');
});
Route::prefix('/public/booking/{slug}')->where(['slug' => '[a-z0-9-]+', 'post' => '[a-z0-9-]+'])->group(function () {
    Route::get('/blog', [\App\Http\Controllers\Api\BlogController::class, 'publicIndex'])->middleware('throttle:public-booking-read');
    Route::get('/blog/{post}', [\App\Http\Controllers\Api\BlogController::class, 'publicShow'])->middleware('throttle:public-booking-read');
    Route::post('/blog/{post}/view', [\App\Http\Controllers\Api\BlogController::class, 'publicView'])->middleware('throttle:60,1,blog-view');
    Route::get('/blog-covers/{post}', [\App\Http\Controllers\Api\BlogController::class, 'publicCover'])->middleware('throttle:240,1,blog-cover');
});
Route::get('/blog-images/{file}', [\App\Http\Controllers\Api\BlogController::class, 'image'])->where('file', '[a-f0-9-]{36}\.(jpg|png|webp)')->middleware('throttle:600,1,blog-images');
Route::get('/public/booking/{slug}/days', [\App\Http\Controllers\Api\PublicBookingController::class, 'publicDays'])->where(['slug' => '[a-z0-9-]+'])->middleware('throttle:public-booking-read');
Route::prefix('/public/marketplace')->group(function () {
    $c = \App\Http\Controllers\Api\PublicMarketplaceController::class;
    Route::get('/status', [$c, 'status'])->middleware('throttle:public-booking-read');
    Route::get('/search', [$c, 'search'])->middleware('throttle:public-booking-read');
    Route::get('/filters', [$c, 'filters'])->middleware('throttle:public-booking-read');
    Route::get('/sitemap', [$c, 'sitemap'])->middleware('throttle:60,1');
    Route::get('/listings/{slug}', [$c, 'listing'])->where('slug', '[a-z0-9-]+')->middleware('throttle:public-booking-read');
    Route::post('/listings/{slug}/report', [$c, 'report'])->where('slug', '[a-z0-9-]+')->middleware('throttle:10,1');
    Route::get('/images/{image}', [$c, 'image'])->whereUuid('image')->middleware('throttle:600,1,marketplace-images');
});
Route::prefix('/public/booking/{slug}')->where(['slug' => '[a-z0-9-]+'])->group(function () {
    $c = \App\Http\Controllers\Api\PublicSiteController::class;
    Route::get('/site', [$c, 'show'])->middleware('throttle:public-booking-read');
    Route::get('/reviews', [$c, 'reviews'])->middleware('throttle:public-booking-read');
    Route::get('/reviews/{review}/photo', [$c, 'reviewPhoto'])->whereUuid('review')->middleware('throttle:600,1,site-photos');
    Route::post('/review-link', [$c, 'askReview'])->middleware('throttle:review-link');
    Route::get('/photos/{photo}', [$c, 'photo'])->whereUuid('photo')->middleware('throttle:600,1,site-photos');
    Route::get('/team/{professional}/photo', [$c, 'teamPhoto'])->whereUuid('professional')->middleware('throttle:600,1,site-photos');
    Route::get('/app', [$c, 'app'])->middleware('throttle:public-booking-read');
    Route::get('/app-icon', [$c, 'appIcon'])->middleware('throttle:600,1,site-photos');
});
Route::get('/public/sites/sitemap', [\App\Http\Controllers\Api\PublicSiteController::class, 'sitemap'])->middleware('throttle:60,1,sites-sitemap');
Route::get('/public/sites', [\App\Http\Controllers\Api\SiteAddressController::class, 'publicSite'])->middleware('throttle:600,1,public-sites');
Route::get('/tls/ask', [\App\Http\Controllers\Api\SiteAddressController::class, 'tlsAsk'])->middleware('throttle:600,1,tls-ask');
Route::get('/public/link/{slug}', [\App\Http\Controllers\Api\PublicLinkController::class, 'show'])->where(['slug' => '[a-z0-9-]+'])->middleware('throttle:public-booking-read');
Route::post('/public/link/{slug}/visit', [\App\Http\Controllers\Api\PublicLinkController::class, 'visit'])->where(['slug' => '[a-z0-9-]+'])->middleware('throttle:60,1,link-visit');
Route::get('/public/gift-cards/{token}', [\App\Http\Controllers\Api\PublicGiftCardController::class, 'show'])->where(['token' => '[A-Za-z0-9]{48}'])->middleware('throttle:30,1,gift-view');
Route::prefix('/public/surveys/{token}')->where(['token' => '[A-Za-z0-9]+'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\PublicSurveyController::class, 'show'])->middleware('throttle:public-booking-read');
    Route::post('/', [\App\Http\Controllers\Api\PublicSurveyController::class, 'answer'])->middleware('throttle:public-booking-write');
    Route::post('/google', [\App\Http\Controllers\Api\PublicSurveyController::class, 'google'])->middleware('throttle:public-booking-read');
});

Route::get('/calendar/{token}.ics', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'calendar'])->middleware('throttle:60,1');

Route::prefix('docs')->middleware('throttle:60,1')->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\ApiDocsController::class, 'page']);
    Route::get('/openapi.yaml', [\App\Http\Controllers\Api\ApiDocsController::class, 'yaml']);
    Route::get('/openapi.json', [\App\Http\Controllers\Api\ApiDocsController::class, 'json']);
});

Route::prefix('v1')->middleware(['throttle:public-api-ip', \App\Http\Middleware\AuthenticateApiKey::class, 'idempotent'])->group(function () {
    Route::get('/services', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'services']);
    Route::get('/branches', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'branches']);
    Route::get('/professionals', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'professionals']);
    Route::get('/availability', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'availability']);
    Route::get('/appointments', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'appointments']);
    Route::post('/appointments', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'storeAppointment']);
    Route::get('/appointments/{appointment}', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'showAppointment'])->whereUuid('appointment');
    Route::post('/appointments/{appointment}/cancel', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'cancelAppointment'])->whereUuid('appointment');
    Route::get('/customers', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'customers']);
    Route::post('/customers', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'storeCustomer']);
    Route::get('/customers/{customer}', [\App\Http\Controllers\Api\V1\PublicApiController::class, 'showCustomer'])->whereUuid('customer');
});

Route::get('/modules', function () {
    return SaasModule::orderBy('sort_order')->get(['key', 'name', 'is_core', 'sort_order', 'group_key', 'group_title', 'group_sort', 'hint', 'off_effect']);
});

Route::get('/business-types', function () {
    return BusinessType::where('status', 'active')->orderBy('sort_order')->get()
        ->sortBy(fn (BusinessType $type) => [$type->slug === 'generic' ? 1 : 0, BusinessType::groupPosition($type->group), $type->sort_order])
        ->values();
});

Route::get('/plans', function () {
    return SaaSPlan::where('status', 'active')->where('is_public_catalog', true)->orderBy('presentation_order')->get();
});

Route::prefix('web')->group(function () {
    Route::get('/site', [\App\Http\Controllers\Api\WebController::class, 'site'])->middleware('throttle:240,1,web-site');
    Route::get('/rubros/{slug}', [\App\Http\Controllers\Api\WebController::class, 'businessType'])->where('slug', '[a-z0-9_-]+')->middleware('throttle:240,1,web-businessType');
    Route::get('/rubros/{slug}/image', [\App\Http\Controllers\Api\WebController::class, 'businessTypeImage'])->where('slug', '[a-z0-9_-]+')->middleware('throttle:240,1,web-businessTypeImage');
    Route::get('/posts', [\App\Http\Controllers\Api\WebController::class, 'posts'])->middleware('throttle:240,1,web-posts');
    Route::get('/posts/{post}/cover', [\App\Http\Controllers\Api\WebController::class, 'cover'])->middleware('throttle:240,1,web-cover');
    Route::get('/blog/{slug}', [\App\Http\Controllers\Api\WebController::class, 'post'])->where('slug', '[a-z0-9-]+')->middleware('throttle:240,1,web-post');
    Route::get('/demo', [\App\Http\Controllers\Api\WebController::class, 'demo'])->middleware('throttle:240,1,web-demo');
    Route::post('/demo/panel', [\App\Http\Controllers\Api\DemoBusinessController::class, 'open'])->middleware('throttle:demo-panel');
    Route::get('/preview/{token}', [\App\Http\Controllers\Api\WebController::class, 'preview'])->where('token', '[A-Za-z0-9._-]+')->middleware('throttle:120,1,web-preview');
    Route::get('/sitemap', [\App\Http\Controllers\Api\WebController::class, 'sitemap'])->middleware('throttle:120,1,web-sitemap');
    Route::get('/legal/{page}', [\App\Http\Controllers\Api\WebController::class, 'legal'])->middleware('throttle:120,1,web-legal');
    Route::post('/visit', [\App\Http\Controllers\Api\WebController::class, 'visit'])->middleware('throttle:60,1,web-visit');
    Route::post('/leads', [\App\Http\Controllers\Api\WebController::class, 'lead'])->middleware(['throttle:5,1,web-lead', 'idempotent']);
    Route::post('/coupon', [\App\Http\Controllers\Api\WebController::class, 'coupon'])->middleware('throttle:20,1,web-coupon');
    Route::get('/proposals/{token}', [\App\Http\Controllers\Api\WebController::class, 'proposal'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:30,1,web-proposals');
    Route::post('/chat', [\App\Http\Controllers\Api\PlanOperationsController::class, 'chatLead'])->middleware(['throttle:5,1,web-chat', 'idempotent']);
    Route::get('/chat/messages', [\App\Http\Controllers\Api\SiteChatController::class, 'index'])->middleware('throttle:40,1,web-chat-read');
    Route::post('/chat/messages', [\App\Http\Controllers\Api\SiteChatController::class, 'store'])->middleware('throttle:15,1,web-chat-write');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'user']);
    Route::put('/account/theme', [\App\Http\Controllers\Api\AccountThemeController::class, 'update'])->middleware('throttle:30,1');
    Route::post('/logout', [LoginController::class, 'logout']);
    Route::get('/session', [LoginController::class, 'ping'])->middleware('throttle:30,1');
    Route::post('/impersonation/stop', [ImpersonationController::class, 'stop']);
});

Route::middleware(['auth:sanctum', 'saas', 'idempotent'])->group(function () {
    Route::get('/tenants', [TenantController::class, 'index']);
    Route::get('/tenants/{tenant}', [TenantController::class, 'show']);
    Route::post('/tenants/{tenant}/impersonate', [ImpersonationController::class, 'start']);
    Route::get('/admin/support', [\App\Http\Controllers\Api\PlatformSupportController::class, 'index']);
    Route::get('/admin/support/{ticket}', [\App\Http\Controllers\Api\PlatformSupportController::class, 'show'])->whereUuid('ticket');
    Route::post('/admin/support/{ticket}/messages', [\App\Http\Controllers\Api\PlatformSupportController::class, 'reply'])->whereUuid('ticket');
    Route::put('/admin/support/{ticket}', [\App\Http\Controllers\Api\PlatformSupportController::class, 'update'])->whereUuid('ticket');
    Route::get('/admin/support/{ticket}/files/{message}', [\App\Http\Controllers\Api\PlatformSupportController::class, 'file'])->whereUuid(['ticket', 'message']);
    Route::get('/admin/home', [\App\Http\Controllers\Api\PlatformHomeController::class, 'show']);
    Route::get('/admin/menu', [\App\Http\Controllers\Api\PlatformHomeController::class, 'menu']);
    Route::get('/admin/tenants/{tenant}/contact', [\App\Http\Controllers\Api\PlatformHomeController::class, 'contact'])->whereUuid('tenant');
    Route::get('/admin/health', [\App\Http\Controllers\Api\PlatformSupportController::class, 'health']);
    Route::get('/admin/inbox', [\App\Http\Controllers\Api\PlatformInboxController::class, 'index']);
    Route::get('/admin/inbox/waiting', [\App\Http\Controllers\Api\PlatformInboxController::class, 'waiting']);
    Route::get('/admin/inbox/options', [\App\Http\Controllers\Api\PlatformInboxController::class, 'options']);
    Route::get('/admin/inbox/settings', [\App\Http\Controllers\Api\PlatformInboxController::class, 'settings']);
    Route::put('/admin/inbox/settings', [\App\Http\Controllers\Api\PlatformInboxController::class, 'saveSettings'])->middleware('saas:admin');
    Route::put('/admin/inbox/switches', [\App\Http\Controllers\Api\PlatformInboxController::class, 'switches'])->middleware('saas:admin');
    Route::get('/admin/inbox/channels', [\App\Http\Controllers\Api\PlatformInboxController::class, 'channels'])->middleware('saas:admin');
    Route::put('/admin/inbox/channels/meta', [\App\Http\Controllers\Api\PlatformInboxController::class, 'saveMeta'])->middleware('saas:admin');
    Route::post('/admin/inbox/channels/meta/test', [\App\Http\Controllers\Api\PlatformInboxController::class, 'testMeta'])->middleware(['saas:admin', 'throttle:20,1,platform-meta-test']);
    Route::delete('/admin/inbox/channels/meta', [\App\Http\Controllers\Api\PlatformInboxController::class, 'removeMeta'])->middleware('saas:admin');
    Route::get('/admin/inbox/{thread}', [\App\Http\Controllers\Api\PlatformInboxController::class, 'show'])->whereUuid('thread');
    Route::put('/admin/inbox/{thread}', [\App\Http\Controllers\Api\PlatformInboxController::class, 'update'])->whereUuid('thread');
    Route::post('/admin/inbox/{thread}/messages', [\App\Http\Controllers\Api\PlatformInboxController::class, 'reply'])->whereUuid('thread')->middleware('throttle:60,1,platform-inbox-reply');
    Route::post('/admin/inbox/{thread}/suggestion', [\App\Http\Controllers\Api\PlatformInboxController::class, 'suggestion'])->whereUuid('thread')->middleware('throttle:20,1,platform-inbox-suggestion');
    Route::post('/admin/inbox/{thread}/lead', [\App\Http\Controllers\Api\PlatformInboxController::class, 'lead'])->whereUuid('thread');
    Route::post('/admin/inbox/{thread}/notes', [\App\Http\Controllers\Api\PlatformInboxController::class, 'note'])->whereUuid('thread');
    Route::get('/admin/platform-campaigns', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'index'])->middleware('saas:admin');
    Route::get('/admin/platform-campaigns/options', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'options'])->middleware('saas:admin');
    Route::post('/admin/platform-campaigns/audience', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'audience'])->middleware(['saas:admin', 'throttle:120,1,platform-campaign-audience']);
    Route::post('/admin/platform-campaigns', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'store'])->middleware('saas:admin');
    Route::get('/admin/platform-campaigns/{platformCampaign}', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'show'])->whereUuid('platformCampaign')->middleware('saas:admin');
    Route::put('/admin/platform-campaigns/{platformCampaign}', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'update'])->whereUuid('platformCampaign')->middleware('saas:admin');
    Route::delete('/admin/platform-campaigns/{platformCampaign}', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'destroy'])->whereUuid('platformCampaign')->middleware('saas:admin');
    Route::get('/admin/platform-campaigns/{platformCampaign}/recipients', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'recipients'])->whereUuid('platformCampaign')->middleware('saas:admin');
    Route::post('/admin/platform-campaigns/{platformCampaign}/send', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'send'])->whereUuid('platformCampaign')->middleware(['saas:admin', 'throttle:20,1,platform-campaign-send']);
    Route::post('/admin/platform-campaigns/{platformCampaign}/test', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'test'])->whereUuid('platformCampaign')->middleware(['saas:admin', 'throttle:10,1,platform-campaign-test']);
    Route::post('/admin/platform-campaigns/{platformCampaign}/cancel', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'cancel'])->whereUuid('platformCampaign')->middleware('saas:admin');
    Route::post('/admin/platform-campaigns/{platformCampaign}/duplicate', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'duplicate'])->whereUuid('platformCampaign')->middleware('saas:admin');
    Route::post('/admin/platform-campaigns/{platformCampaign}/resend', [\App\Http\Controllers\Api\PlatformCampaignController::class, 'resend'])->whereUuid('platformCampaign')->middleware(['saas:admin', 'throttle:20,1,platform-campaign-send']);
    Route::get('/admin/platform-automations', [\App\Http\Controllers\Api\PlatformAutomationController::class, 'index'])->middleware('saas:admin');
    Route::get('/admin/platform-automations/options', [\App\Http\Controllers\Api\PlatformAutomationController::class, 'options'])->middleware('saas:admin');
    Route::post('/admin/platform-automations/estimate', [\App\Http\Controllers\Api\PlatformAutomationController::class, 'estimate'])->middleware(['saas:admin', 'throttle:120,1,platform-automation-estimate']);
    Route::post('/admin/platform-automations', [\App\Http\Controllers\Api\PlatformAutomationController::class, 'store'])->middleware('saas:admin');
    Route::get('/admin/platform-automations/{platformAutomation}', [\App\Http\Controllers\Api\PlatformAutomationController::class, 'show'])->whereUuid('platformAutomation')->middleware('saas:admin');
    Route::put('/admin/platform-automations/{platformAutomation}', [\App\Http\Controllers\Api\PlatformAutomationController::class, 'update'])->whereUuid('platformAutomation')->middleware('saas:admin');
    Route::delete('/admin/platform-automations/{platformAutomation}', [\App\Http\Controllers\Api\PlatformAutomationController::class, 'destroy'])->whereUuid('platformAutomation')->middleware('saas:admin');
    Route::post('/admin/platform-automations/{platformAutomation}/test', [\App\Http\Controllers\Api\PlatformAutomationController::class, 'test'])->whereUuid('platformAutomation')->middleware(['saas:admin', 'throttle:10,1,platform-automation-test']);
    Route::get('/admin/web/funnel', [\App\Http\Controllers\Api\PlatformWebController::class, 'funnel']);
    Route::get('/admin/funnel/extras', [\App\Http\Controllers\Api\PlatformFunnelController::class, 'extras']);
    Route::get('/admin/web/leads', [\App\Http\Controllers\Api\PlatformLeadController::class, 'index']);
    Route::post('/admin/web/leads', [\App\Http\Controllers\Api\PlatformLeadController::class, 'store']);
    Route::get('/admin/web/leads/results', [\App\Http\Controllers\Api\PlatformLeadController::class, 'results']);
    Route::get('/admin/web/leads/settings', [\App\Http\Controllers\Api\PlatformLeadController::class, 'settings']);
    Route::put('/admin/web/leads/settings', [\App\Http\Controllers\Api\PlatformLeadController::class, 'saveSettings'])->middleware('saas:admin');
    Route::get('/admin/web/leads/export', [\App\Http\Controllers\Api\PlatformLeadController::class, 'export'])->middleware(['saas:admin', 'throttle:20,1,crm-export']);
    Route::get('/admin/web/leads/{lead}', [\App\Http\Controllers\Api\PlatformLeadController::class, 'show'])->whereUuid('lead');
    Route::put('/admin/web/leads/{lead}', [\App\Http\Controllers\Api\PlatformLeadController::class, 'update'])->whereUuid('lead');
    Route::put('/admin/web/leads/{lead}/stage', [\App\Http\Controllers\Api\PlatformLeadController::class, 'stage'])->whereUuid('lead');
    Route::post('/admin/web/leads/{lead}/notes', [\App\Http\Controllers\Api\PlatformLeadController::class, 'note'])->whereUuid('lead');
    Route::get('/admin/web/leads/{lead}/activity', [\App\Http\Controllers\Api\PlatformLeadController::class, 'activity'])->whereUuid('lead');
    Route::post('/admin/web/leads/{lead}/activity', [\App\Http\Controllers\Api\PlatformLeadController::class, 'record'])->whereUuid('lead')->middleware('throttle:60,1,crm-activity');
    Route::get('/admin/web/leads/{lead}/tasks', [\App\Http\Controllers\Api\PlatformLeadController::class, 'tasks'])->whereUuid('lead');
    Route::post('/admin/web/leads/{lead}/tasks', [\App\Http\Controllers\Api\PlatformLeadController::class, 'storeTask'])->whereUuid('lead');
    Route::get('/admin/web/leads/{lead}/proposals', [\App\Http\Controllers\Api\PlatformLeadController::class, 'proposals'])->whereUuid('lead');
    Route::post('/admin/web/leads/{lead}/proposals', [\App\Http\Controllers\Api\PlatformLeadController::class, 'storeProposal'])->whereUuid('lead')->middleware('throttle:60,1,crm-proposals');
    Route::get('/admin/web/lead-tasks', [\App\Http\Controllers\Api\PlatformLeadController::class, 'allTasks']);
    Route::put('/admin/web/lead-tasks/{task}', [\App\Http\Controllers\Api\PlatformLeadController::class, 'updateTask'])->whereUuid('task');
    Route::delete('/admin/web/lead-tasks/{task}', [\App\Http\Controllers\Api\PlatformLeadController::class, 'destroyTask'])->whereUuid('task');

    Route::get('/admin/microsite', [\App\Http\Controllers\Api\PlatformMicrositeController::class, 'show']);
    Route::put('/admin/microsite', [\App\Http\Controllers\Api\PlatformMicrositeController::class, 'save'])->middleware('saas:admin');
    Route::get('/admin/marketplace', [\App\Http\Controllers\Api\PlatformMarketplaceController::class, 'index']);
    Route::get('/admin/marketplace/reviews/{review}/photo', [\App\Http\Controllers\Api\PlatformMarketplaceController::class, 'photo'])->whereUuid('review');
    Route::middleware('saas:admin')->group(function () {
        Route::put('/admin/marketplace/search', [\App\Http\Controllers\Api\PlatformMarketplaceController::class, 'search']);
        Route::put('/admin/marketplace/listings/{tenant}/suspend', [\App\Http\Controllers\Api\PlatformMarketplaceController::class, 'suspend'])->whereUuid('tenant');
        Route::post('/admin/marketplace/listings/{tenant}/refresh', [\App\Http\Controllers\Api\PlatformMarketplaceController::class, 'refresh'])->whereUuid('tenant')->middleware('throttle:30,1');
        Route::put('/admin/marketplace/reviews/{review}/photo', [\App\Http\Controllers\Api\PlatformMarketplaceController::class, 'hidePhoto'])->whereUuid('review');
        Route::put('/admin/marketplace/reviews/{review}/hide', [\App\Http\Controllers\Api\PlatformMarketplaceController::class, 'hideReview'])->whereUuid('review');
        Route::put('/admin/marketplace/reports/{report}', [\App\Http\Controllers\Api\PlatformMarketplaceController::class, 'resolve'])->whereUuid('report');
        Route::get('/admin/audit', [\App\Http\Controllers\Api\AuditController::class, 'platform']);
        Route::get('/admin/platform-users', [\App\Http\Controllers\Api\PlatformUserController::class, 'index']);
        Route::post('/admin/platform-users', [\App\Http\Controllers\Api\PlatformUserController::class, 'store'])->middleware('throttle:30,1');
        Route::put('/admin/platform-users/{user}', [\App\Http\Controllers\Api\PlatformUserController::class, 'update'])->whereUuid('user');
        Route::post('/admin/platform-users/{user}/password', [\App\Http\Controllers\Api\PlatformUserController::class, 'password'])->whereUuid('user')->middleware('throttle:20,1');
        Route::post('/admin/platform-users/{user}/invite', [\App\Http\Controllers\Api\PlatformUserController::class, 'invite'])->whereUuid('user')->middleware('throttle:10,1');
        Route::delete('/admin/platform-users/{user}/invite', [\App\Http\Controllers\Api\PlatformUserController::class, 'cancelInvite'])->whereUuid('user')->middleware('throttle:20,1');
        Route::get('/admin/backups', [\App\Http\Controllers\Api\AdminBackupController::class, 'index']);
        Route::post('/admin/backups', [\App\Http\Controllers\Api\AdminBackupController::class, 'store'])->middleware('throttle:5,1');
        Route::post('/admin/backups/{backup}/restore', [\App\Http\Controllers\Api\AdminBackupController::class, 'restore'])->middleware('throttle:5,1')->whereUuid('backup');
        Route::delete('/admin/backups/{backup}', [\App\Http\Controllers\Api\AdminBackupController::class, 'destroy'])->whereUuid('backup');
        Route::post('/admin/data-exports', [DataExportController::class, 'platform'])->middleware('throttle:60,1');
        Route::post('/admin/data-exports/pdf', [DataExportController::class, 'platformPdf'])->middleware('throttle:20,1');
        Route::post('/tenants', [TenantController::class, 'store']);
        Route::put('/tenants/{tenant}', [TenantController::class, 'update']);
        Route::delete('/tenants/{tenant}', [TenantController::class, 'destroy']);
        Route::post('/tenants/{tenant}/deletion/cancel', [TenantController::class, 'cancelDeletion']);
        Route::post('/tenants/{tenant}/suspend', [TenantController::class, 'suspend']);
        Route::post('/tenants/{tenant}/reactivate', [TenantController::class, 'reactivate']);
        Route::put('/tenants/{tenant}/plan', [TenantController::class, 'changePlan']);
        Route::put('/tenants/{tenant}/business-type', [TenantController::class, 'changeBusinessType']);
        Route::get('/tenants/{tenant}/business-type/preview', [\App\Http\Controllers\Api\BusinessTypeChangeController::class, 'preview']);
        Route::get('/tenants/{tenant}/business-type/last-change', [\App\Http\Controllers\Api\BusinessTypeChangeController::class, 'lastChange']);
        Route::post('/tenants/{tenant}/business-type/undo', [\App\Http\Controllers\Api\BusinessTypeChangeController::class, 'undo']);
        Route::put('/tenants/{tenant}/modules', [TenantController::class, 'updateModules']);

        Route::post('/tenants/{tenant}/subscription/payments', [TenantSubscriptionController::class, 'registerPayment']);
        Route::post('/tenants/{tenant}/subscription/payments/{invoice}/void', [TenantSubscriptionController::class, 'voidPayment'])->whereUuid('invoice');
        Route::put('/tenants/{tenant}/subscription/extend', [TenantSubscriptionController::class, 'extend']);
        Route::post('/tenants/{tenant}/subscription/cancel', [TenantSubscriptionController::class, 'cancel']);
        Route::post('/tenants/{tenant}/subscription/past-due', [TenantSubscriptionController::class, 'markPastDue']);

        Route::apiResource('saas-plans', SaaSPlanController::class);
        Route::get('/admin/platform-settings', [PlatformSettingController::class, 'show']);
        Route::get('/admin/complaints', [\App\Http\Controllers\Api\ComplaintController::class, 'index']);
        Route::get('/admin/complaints/{complaint}', [\App\Http\Controllers\Api\ComplaintController::class, 'show']);
        Route::put('/admin/complaints/{complaint}', [\App\Http\Controllers\Api\ComplaintController::class, 'answer']);
        Route::get('/admin/platform-mail', [\App\Http\Controllers\Api\PlatformMailController::class, 'show']);
        Route::put('/admin/platform-mail', [\App\Http\Controllers\Api\PlatformMailController::class, 'update']);
        Route::delete('/admin/platform-mail', [\App\Http\Controllers\Api\PlatformMailController::class, 'destroy']);
        Route::post('/admin/platform-mail/test', [\App\Http\Controllers\Api\PlatformMailController::class, 'test'])->middleware('throttle:10,1');
        Route::get('/admin/platform-mail/bounces', [\App\Http\Controllers\Api\PlatformMailController::class, 'bounces']);
        Route::delete('/admin/platform-mail/bounces/{id}', [\App\Http\Controllers\Api\PlatformMailController::class, 'releaseBounce'])->whereUuid('id');
        Route::get('/admin/integrations/status', [\App\Http\Controllers\Api\PlatformIntegrationStatusController::class, 'show']);
        Route::get('/admin/integrations', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'show']);
        Route::put('/admin/integrations/ai', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'saveAi']);
        Route::post('/admin/integrations/ai/test', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'testAi'])->middleware('throttle:10,1');
        Route::put('/admin/integrations/captcha', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'saveCaptcha']);
        Route::put('/admin/integrations/backup-storage', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'saveBackupStorage']);
        Route::post('/admin/integrations/backup-storage/test', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'testBackupStorage'])->middleware('throttle:10,1,backup-storage-test');
        Route::delete('/admin/integrations/backup-storage', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'destroyBackupStorage']);
        Route::delete('/admin/integrations/ai', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'destroyAi']);
        Route::put('/admin/integrations/ruc', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'saveRuc'])->middleware('throttle:10,1,ruc-save');
        Route::post('/admin/integrations/ruc/test', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'testRuc'])->middleware('throttle:10,1,ruc-test');
        Route::delete('/admin/integrations/ruc', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'destroyRuc']);
        Route::get('/admin/integrations/meta-app', [\App\Http\Controllers\Api\PlatformMetaAppController::class, 'show']);
        Route::put('/admin/integrations/meta-app', [\App\Http\Controllers\Api\PlatformMetaAppController::class, 'update'])->middleware('throttle:10,1,meta-app-save');
        Route::post('/admin/integrations/meta-app/test', [\App\Http\Controllers\Api\PlatformMetaAppController::class, 'test'])->middleware('throttle:10,1,meta-app-test');
        Route::post('/admin/integrations/meta-app/verify-token', [\App\Http\Controllers\Api\PlatformMetaAppController::class, 'verifyToken'])->middleware('throttle:10,1,meta-app-verify-token');
        Route::delete('/admin/integrations/meta-app', [\App\Http\Controllers\Api\PlatformMetaAppController::class, 'destroy']);
        Route::get('/admin/whatsapp-connections', [\App\Http\Controllers\Api\PlatformMetaAppController::class, 'connections']);
        Route::delete('/admin/integrations/captcha', [\App\Http\Controllers\Api\PlatformIntegrationController::class, 'destroyCaptcha']);

        Route::get('/admin/payment-webhooks', [\App\Http\Controllers\Api\GatewayWebhookController::class, 'platformIndex']);
        Route::post('/admin/payment-webhooks/{webhook}/retry', [\App\Http\Controllers\Api\GatewayWebhookController::class, 'platformRetry'])->whereUuid('webhook')->middleware('throttle:30,1');

        Route::post('/tenants/{tenant}/users/{user}/security', [TenantController::class, 'userSecurity']);
        Route::post('/tenants/{tenant}/users/{user}/password', [TenantController::class, 'userPassword']);
        Route::post('/tenants/{tenant}/users/{user}/invite', [TenantController::class, 'userInvite'])->middleware('throttle:10,1');
        Route::put('/tenants/{tenant}/users/{user}/email', [TenantController::class, 'userEmail']);
        Route::get('/admin/platform-rules', [\App\Http\Controllers\Api\PlatformRuleController::class, 'show']);
        Route::put('/admin/platform-rules', [\App\Http\Controllers\Api\PlatformRuleController::class, 'save']);
        Route::get('/admin/reports', [\App\Http\Controllers\Api\PlatformReportController::class, 'show']);
        Route::get('/admin/reports/options', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'options']);
        Route::post('/admin/reports/query', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'query'])->middleware('throttle:60,1,platform-reports-query');
        Route::post('/admin/reports/query/rows', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'rows'])->middleware('throttle:60,1,platform-reports-rows');
        Route::post('/admin/reports/query/export', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'export'])->middleware('throttle:20,1,platform-reports-export');
        Route::get('/admin/reports/saved', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'saved']);
        Route::post('/admin/reports/saved', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'store']);
        Route::put('/admin/reports/saved/{report}', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'update'])->whereUuid('report');
        Route::delete('/admin/reports/saved/{report}', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'destroy'])->whereUuid('report');
        Route::put('/admin/reports/saved/{report}/schedule', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'schedule'])->whereUuid('report');
        Route::delete('/admin/reports/saved/{report}/schedule', [\App\Http\Controllers\Api\PlatformReportBuilderController::class, 'unschedule'])->whereUuid('report');
        Route::get('/admin/reports/summary', [\App\Http\Controllers\Api\PlatformReportController::class, 'summary']);
        Route::put('/admin/support-settings', [\App\Http\Controllers\Api\PlatformSupportController::class, 'settings']);
        Route::get('/admin/announcements', [\App\Http\Controllers\Api\AnnouncementController::class, 'index']);
        Route::post('/admin/announcements', [\App\Http\Controllers\Api\AnnouncementController::class, 'store']);
        Route::put('/admin/announcements/{announcement}', [\App\Http\Controllers\Api\AnnouncementController::class, 'update'])->whereUuid('announcement');
        Route::delete('/admin/announcements/{announcement}', [\App\Http\Controllers\Api\AnnouncementController::class, 'destroy'])->whereUuid('announcement');
        Route::get('/admin/web/coupons', [\App\Http\Controllers\Api\PlatformWebController::class, 'coupons']);
        Route::post('/admin/web/coupons', [\App\Http\Controllers\Api\PlatformWebController::class, 'storeCoupon']);
        Route::put('/admin/web/coupons/{coupon}', [\App\Http\Controllers\Api\PlatformWebController::class, 'updateCoupon'])->whereUuid('coupon');
        Route::delete('/admin/web/coupons/{coupon}', [\App\Http\Controllers\Api\PlatformWebController::class, 'destroyCoupon'])->whereUuid('coupon');
        Route::get('/admin/web/settings', [\App\Http\Controllers\Api\PlatformWebController::class, 'settings']);
        Route::put('/admin/web/settings', [\App\Http\Controllers\Api\PlatformWebController::class, 'updateSettings']);
        Route::get('/admin/web/rubros', [\App\Http\Controllers\Api\PlatformRubroPageController::class, 'index']);
        Route::get('/admin/web/rubros/{slug}', [\App\Http\Controllers\Api\PlatformRubroPageController::class, 'show'])->where('slug', '[a-z0-9_-]+');
        Route::put('/admin/web/rubros/{slug}', [\App\Http\Controllers\Api\PlatformRubroPageController::class, 'update'])->where('slug', '[a-z0-9_-]+');
        Route::delete('/admin/web/rubros/{slug}/texts', [\App\Http\Controllers\Api\PlatformRubroPageController::class, 'restore'])->where('slug', '[a-z0-9_-]+');
        Route::post('/admin/web/rubros/{slug}/image', [\App\Http\Controllers\Api\PlatformRubroPageController::class, 'uploadImage'])->where('slug', '[a-z0-9_-]+');
        Route::delete('/admin/web/rubros/{slug}/image', [\App\Http\Controllers\Api\PlatformRubroPageController::class, 'removeImage'])->where('slug', '[a-z0-9_-]+');
        Route::get('/admin/site/images', [\App\Http\Controllers\Api\SiteImageController::class, 'index']);
        Route::post('/admin/site/images/{slot}', [\App\Http\Controllers\Api\SiteImageController::class, 'store'])->where('slot', '[a-z0-9_:-]+')->middleware('throttle:60,1,site-images');
        Route::put('/admin/site/images/{slot}', [\App\Http\Controllers\Api\SiteImageController::class, 'update'])->where('slot', '[a-z0-9_:-]+');
        Route::delete('/admin/site/images/{slot}', [\App\Http\Controllers\Api\SiteImageController::class, 'destroy'])->where('slot', '[a-z0-9_:-]+');
        Route::get('/admin/site/colors', [\App\Http\Controllers\Api\SiteColorController::class, 'show']);
        Route::put('/admin/site/colors', [\App\Http\Controllers\Api\SiteColorController::class, 'update']);
        Route::get('/admin/site/home', [\App\Http\Controllers\Api\SiteHomeController::class, 'show']);
        Route::put('/admin/site/home', [\App\Http\Controllers\Api\SiteHomeController::class, 'update']);
        Route::delete('/admin/site/home', [\App\Http\Controllers\Api\SiteHomeController::class, 'discard']);
        Route::post('/admin/site/home/publish', [\App\Http\Controllers\Api\SiteHomeController::class, 'publish']);
        Route::post('/admin/site/home/versions/{version}/restore', [\App\Http\Controllers\Api\SiteHomeController::class, 'restore'])->whereUuid('version');
        Route::get('/admin/site/demo', [\App\Http\Controllers\Api\SiteHomeController::class, 'demo']);
        Route::put('/admin/site/demo', [\App\Http\Controllers\Api\SiteHomeController::class, 'saveDemo']);
        Route::delete('/admin/site/demo', [\App\Http\Controllers\Api\SiteHomeController::class, 'restoreDemo']);
        Route::get('/admin/site/demo-businesses', [\App\Http\Controllers\Api\DemoBusinessController::class, 'show']);
        Route::put('/admin/site/demo-businesses', [\App\Http\Controllers\Api\DemoBusinessController::class, 'save']);
        Route::put('/admin/web/rubros/{slug}/sign', [\App\Http\Controllers\Api\PlatformRubroPageController::class, 'sign'])->where('slug', '[a-z0-9_-]+');
        Route::get('/admin/web/blog-ideas', [\App\Http\Controllers\Api\PlatformWebController::class, 'ideas']);
        Route::put('/admin/web/blog-ideas', [\App\Http\Controllers\Api\PlatformWebController::class, 'saveIdeas']);
        Route::post('/admin/web/posts/ai', [\App\Http\Controllers\Api\PlatformWebController::class, 'writePost'])->middleware('throttle:10,1,web-posts-ai');
        Route::post('/admin/web/posts/autosave', [\App\Http\Controllers\Api\PlatformWebController::class, 'autosavePost']);
        Route::get('/admin/web/posts/{post}', [\App\Http\Controllers\Api\PlatformWebController::class, 'showPost'])->whereUuid('post');
        Route::put('/admin/web/posts/{post}/autosave', [\App\Http\Controllers\Api\PlatformWebController::class, 'autosavePost'])->whereUuid('post');
        Route::delete('/admin/web/posts/{post}/revision', [\App\Http\Controllers\Api\PlatformWebController::class, 'dropRevision'])->whereUuid('post');
        Route::get('/admin/web/posts', [\App\Http\Controllers\Api\PlatformWebController::class, 'posts']);
        Route::post('/admin/web/posts', [\App\Http\Controllers\Api\PlatformWebController::class, 'storePost']);
        Route::put('/admin/web/posts/{post}', [\App\Http\Controllers\Api\PlatformWebController::class, 'updatePost'])->whereUuid('post');
        Route::delete('/admin/web/posts/{post}', [\App\Http\Controllers\Api\PlatformWebController::class, 'destroyPost'])->whereUuid('post');
        Route::post('/admin/web/posts/{post}/cover', [\App\Http\Controllers\Api\PlatformWebController::class, 'uploadCover'])->whereUuid('post');
        Route::delete('/admin/web/posts/{post}/cover', [\App\Http\Controllers\Api\PlatformWebController::class, 'removeCover'])->whereUuid('post');
        Route::post('/admin/web/images', [\App\Http\Controllers\Api\BlogController::class, 'uploadImage'])->middleware('throttle:60,1');
        Route::get('/admin/referrals', [\App\Http\Controllers\Api\AnnouncementController::class, 'referrals']);
        Route::put('/admin/referrals', [\App\Http\Controllers\Api\AnnouncementController::class, 'referralSettings']);
        Route::get('/admin/billing', [\App\Http\Controllers\Api\PlatformBillingController::class, 'show']);
        Route::get('/admin/billing/invoices/{invoice}/receipt', [\App\Http\Controllers\Api\PlatformBillingController::class, 'receipt'])->whereUuid('invoice');
        Route::put('/admin/billing', [\App\Http\Controllers\Api\PlatformBillingController::class, 'update']);
        Route::post('/admin/billing/test', [\App\Http\Controllers\Api\PlatformBillingController::class, 'test']);
        Route::put('/admin/billing/methods', [\App\Http\Controllers\Api\PlatformBillingController::class, 'methods']);
        Route::get('/admin/billing/transfers', [\App\Http\Controllers\Api\PlatformBillingController::class, 'transfers']);
        Route::get('/admin/billing/overdue', [\App\Http\Controllers\Api\PlatformBillingController::class, 'overdue']);
        Route::post('/admin/billing/overdue/{subscription}/{action}', [\App\Http\Controllers\Api\PlatformBillingController::class, 'overdueAction'])->whereUuid('subscription')->whereIn('action', ['retry', 'remind', 'extend']);
        Route::put('/admin/billing/cancel-offer', [\App\Http\Controllers\Api\PlatformBillingController::class, 'cancelOffer']);
        Route::get('/admin/billing/cancellations', [\App\Http\Controllers\Api\PlatformBillingController::class, 'cancellations']);
        Route::get('/admin/plan-modules', [\App\Http\Controllers\Api\PlatformPlanModulesController::class, 'index']);
        Route::put('/admin/plan-modules', [\App\Http\Controllers\Api\PlatformPlanModulesController::class, 'update']);
        Route::get('/admin/addons', [\App\Http\Controllers\Api\PlatformAddonController::class, 'index']);
        Route::post('/admin/addons', [\App\Http\Controllers\Api\PlatformAddonController::class, 'store']);
        Route::put('/admin/addons/{addon}', [\App\Http\Controllers\Api\PlatformAddonController::class, 'update'])->whereUuid('addon');
        Route::delete('/admin/addons/{addon}', [\App\Http\Controllers\Api\PlatformAddonController::class, 'destroy'])->whereUuid('addon');
        Route::get('/admin/message-margin', [\App\Http\Controllers\Api\PlatformMarginController::class, 'show']);
        Route::get('/admin/message-margin/export', [\App\Http\Controllers\Api\PlatformMarginController::class, 'export'])->middleware('throttle:20,1,margin-export');
        Route::post('/admin/tenants/{tenant}/courtesy', [\App\Http\Controllers\Api\PlatformCourtesyController::class, 'store'])->whereUuid('tenant')->middleware('throttle:30,1,courtesies');
        Route::delete('/admin/tenants/{tenant}/courtesy/{module}', [\App\Http\Controllers\Api\PlatformCourtesyController::class, 'destroy'])->whereUuid('tenant')->middleware('throttle:30,1,courtesies-end');
        Route::get('/admin/message-rates', [\App\Http\Controllers\Api\PlatformWalletController::class, 'rates']);
        Route::post('/admin/message-rates', [\App\Http\Controllers\Api\PlatformWalletController::class, 'storeRate'])->middleware('throttle:30,1,message-rates');
        Route::put('/admin/message-settings', [\App\Http\Controllers\Api\PlatformWalletController::class, 'settings']);
        Route::get('/admin/whatsapp-brake', [\App\Http\Controllers\Api\PlatformWalletController::class, 'brake']);
        Route::put('/admin/whatsapp-brake', [\App\Http\Controllers\Api\PlatformWalletController::class, 'saveBrake']);
        Route::put('/admin/tenants/{tenant}/whatsapp-brake', [\App\Http\Controllers\Api\PlatformWalletController::class, 'saveTenantBrake'])->whereUuid('tenant');
        Route::get('/admin/message-wallets', [\App\Http\Controllers\Api\PlatformWalletController::class, 'wallets']);
        Route::get('/admin/tenants/{tenant}/wallet', [\App\Http\Controllers\Api\PlatformWalletController::class, 'wallet'])->whereUuid('tenant');
        Route::post('/admin/tenants/{tenant}/wallet/adjust', [\App\Http\Controllers\Api\PlatformWalletController::class, 'adjust'])->whereUuid('tenant')->middleware('throttle:30,1,wallet-adjust');
        Route::get('/admin/gift-card-limits', [\App\Http\Controllers\Api\PlatformWalletController::class, 'giftCardLimits']);
        Route::put('/admin/gift-card-limits', [\App\Http\Controllers\Api\PlatformWalletController::class, 'saveGiftCardLimits']);
        Route::get('/admin/billing/retention', [\App\Http\Controllers\Api\PlatformAddonController::class, 'retention']);
        Route::put('/admin/billing/retention', [\App\Http\Controllers\Api\PlatformAddonController::class, 'saveRetention']);
        Route::get('/admin/billing/whatsapp', [\App\Http\Controllers\Api\PlatformAddonController::class, 'whatsapp']);
        Route::put('/admin/billing/whatsapp', [\App\Http\Controllers\Api\PlatformAddonController::class, 'saveWhatsapp']);
        Route::post('/admin/billing/whatsapp/test', [\App\Http\Controllers\Api\PlatformAddonController::class, 'testWhatsapp'])->middleware('throttle:10,1');
        Route::post('/admin/billing/whatsapp/templates/sync', [\App\Http\Controllers\Api\PlatformAddonController::class, 'syncWhatsappTemplates'])->middleware('throttle:20,1');
        Route::post('/admin/billing/whatsapp/templates', [\App\Http\Controllers\Api\PlatformAddonController::class, 'submitWhatsappTemplate'])->middleware('throttle:20,1');
        Route::delete('/admin/billing/whatsapp', [\App\Http\Controllers\Api\PlatformAddonController::class, 'destroyWhatsapp']);
        Route::get('/admin/billing/invoicing', [\App\Http\Controllers\Api\PlanOperationsController::class, 'invoicing']);
        Route::put('/admin/billing/invoicing', [\App\Http\Controllers\Api\PlanOperationsController::class, 'saveInvoicing']);
        Route::post('/admin/billing/invoices/{invoice}/document', [\App\Http\Controllers\Api\PlanOperationsController::class, 'resendDocument'])->whereUuid('invoice');
        Route::get('/admin/errors', [\App\Http\Controllers\Api\PlanOperationsController::class, 'errors']);
        Route::get('/admin/errors/{error}', [\App\Http\Controllers\Api\PlanOperationsController::class, 'error'])->whereUuid('error');
        Route::put('/admin/errors/{error}', [\App\Http\Controllers\Api\PlanOperationsController::class, 'resolveError'])->whereUuid('error');
        Route::get('/admin/errors-settings', [\App\Http\Controllers\Api\PlanOperationsController::class, 'errorSettings']);
        Route::put('/admin/errors-settings', [\App\Http\Controllers\Api\PlanOperationsController::class, 'saveErrorSettings']);
        Route::get('/admin/queues', [\App\Http\Controllers\Api\QueueMonitorController::class, 'index']);
        Route::post('/admin/queues/retry-all', [\App\Http\Controllers\Api\QueueMonitorController::class, 'retryAll']);
        Route::post('/admin/queues/{job}/retry', [\App\Http\Controllers\Api\QueueMonitorController::class, 'retry']);
        Route::delete('/admin/queues/{job}', [\App\Http\Controllers\Api\QueueMonitorController::class, 'destroy']);
        Route::get('/admin/help-articles', [\App\Http\Controllers\Api\PlanOperationsController::class, 'helpArticles']);
        Route::post('/admin/help-articles', [\App\Http\Controllers\Api\PlanOperationsController::class, 'storeHelpArticle']);
        Route::put('/admin/help-articles/{article}', [\App\Http\Controllers\Api\PlanOperationsController::class, 'updateHelpArticle'])->whereUuid('article');
        Route::put('/admin/billing/dunning',[\App\Http\Controllers\Api\PlatformBillingController::class, 'dunning']);
        Route::post('/admin/billing/transfers/{id}/approve', [\App\Http\Controllers\Api\PlatformBillingController::class, 'approveTransfer'])->whereUuid('id');
        Route::post('/admin/billing/transfers/{id}/reject', [\App\Http\Controllers\Api\PlatformBillingController::class, 'rejectTransfer'])->whereUuid('id');
        Route::get('/admin/billing/transfers/{id}/voucher', [\App\Http\Controllers\Api\PlatformBillingController::class, 'transferVoucher'])->whereUuid('id');
        Route::get('/admin/currencies', [CurrencyController::class, 'platform']);
        Route::put('/admin/currencies/{code}', [CurrencyController::class, 'toggle']);
        Route::put('/admin/platform-settings', [PlatformSettingController::class, 'update']);
        Route::get('/admin/personalization', [PlatformLookController::class, 'show']);
        Route::put('/admin/personalization/{section}', [PlatformLookController::class, 'save']);
        Route::post('/admin/personalization/{section}/reset', [PlatformLookController::class, 'reset']);
        Route::post('/admin/personalization/files/{name}', [PlatformLookController::class, 'upload']);
        Route::delete('/admin/personalization/files/{name}', [PlatformLookController::class, 'remove']);
        Route::get('/admin/business-type-rules', [BusinessTypeController::class, 'ruleCatalog']);
        Route::get('/admin/business-type-roles', [BusinessTypeController::class, 'roleCatalog']);
        Route::apiResource('admin/business-types', BusinessTypeController::class);
        Route::get('/admin/business-types/{business_type}/tenants', [BusinessTypeController::class, 'tenants']);
        Route::post('/admin/business-types/{business_type}/apply', [BusinessTypeController::class, 'apply']);
        Route::post('/admin/business-types/{business_type}/reset', [BusinessTypeController::class, 'reset']);
        Route::get('/admin/business-types/{business_type}/versions', [\App\Http\Controllers\Api\BusinessTypeChangeController::class, 'versions']);
        Route::get('/admin/business-types/{business_type}/versions/{version}', [\App\Http\Controllers\Api\BusinessTypeChangeController::class, 'version']);
        Route::post('/admin/business-types/{business_type}/versions/{version}/restore', [\App\Http\Controllers\Api\BusinessTypeChangeController::class, 'restore']);
        Route::apiResource('tenant-contacts', TenantContactController::class);
    });
});

Route::middleware(['auth:sanctum', 'customer', 'throttle:portal', 'idempotent'])->prefix('portal')->group(function () {
    Route::get('/overview', [PortalController::class, 'overview']);
    Route::get('/appointments/older', [PortalController::class, 'olderAppointments']);
    Route::get('/surveys', [\App\Http\Controllers\Api\PortalSurveyController::class, 'index']);
    Route::put('/surveys/{survey}/consent', [\App\Http\Controllers\Api\PortalSurveyController::class, 'consent'])->whereUuid('survey');
    Route::get('/surveys/{survey}/photo', [\App\Http\Controllers\Api\PortalSurveyController::class, 'photo'])->whereUuid('survey');
    Route::post('/surveys/{survey}/photo', [\App\Http\Controllers\Api\PortalSurveyController::class, 'uploadPhoto'])->whereUuid('survey')->middleware('throttle:20,1');
    Route::delete('/surveys/{survey}/photo', [\App\Http\Controllers\Api\PortalSurveyController::class, 'removePhoto'])->whereUuid('survey');
    Route::get('/help', [\App\Http\Controllers\Api\PlanOperationsController::class, 'portalHelp']);
    Route::get('/privacy', [PortalController::class, 'privacy']);
    Route::post('/privacy/accept', [PortalController::class, 'acceptPrivacyNow']);
    Route::post('/email', [PortalController::class, 'startEmail'])->middleware('throttle:5,1');
    Route::post('/email/confirm', [PortalController::class, 'confirmEmail'])->middleware('throttle:10,1');
    Route::put('/profile', [PortalController::class, 'updateProfile']);
    Route::put('/consents', [PortalController::class, 'updateConsents']);
    Route::put('/password', [PortalController::class, 'updatePassword']);
    Route::post('/dependents', [PortalController::class, 'storeDependent']);
    Route::put('/dependents/{dependent}', [PortalController::class, 'updateDependent']);
    Route::get('/packages', [PortalController::class, 'packages'])->middleware('module:packages|quotes');
    Route::get('/memberships', [PortalController::class, 'memberships'])->middleware('module:memberships');
    Route::get('/benefits', [PortalController::class, 'benefits']);
    Route::get('/purchases/{sale}', [PortalController::class, 'purchase']);
    Route::get('/records', [\App\Http\Controllers\Api\PortalRecordController::class, 'index']);
    Route::get('/records/{record}/pdf', [\App\Http\Controllers\Api\PortalRecordController::class, 'pdf'])->whereUuid('record');

    Route::middleware('module:quotes')->group(function () {
        Route::get('/quotes', [PortalQuoteController::class, 'index']);
        Route::get('/quotes/{quote}/pdf', [PortalQuoteController::class, 'pdf']);
        Route::post('/quotes/{quote}/accept', [PortalQuoteController::class, 'accept'])->middleware('plan:portal');
        Route::post('/quotes/{quote}/installments/pay', [PortalQuoteController::class, 'payInstallment'])->middleware(['plan:portal', 'throttle:20,1'])->whereUuid('quote');
        Route::post('/quotes/{quote}/reject', [PortalQuoteController::class, 'reject']);
    });

    Route::middleware('module:classes')->group(function () {
        Route::get('/classes', [\App\Http\Controllers\Api\PortalClassController::class, 'index']);
        Route::post('/classes/{class}/enroll', [\App\Http\Controllers\Api\PortalClassController::class, 'enroll'])->middleware('plan:portal');
        Route::post('/classes/{class}/leave', [\App\Http\Controllers\Api\PortalClassController::class, 'leave']);
    });

    Route::middleware('module:loyalty')->group(function () {
        Route::get('/gift-cards', [\App\Http\Controllers\Api\PortalGiftCardController::class, 'index']);
        Route::post('/gift-cards', [\App\Http\Controllers\Api\PortalGiftCardController::class, 'buy'])->middleware(['plan:portal', 'throttle:10,1,gift-buy']);
        Route::post('/gift-cards/{giftCard}/resend', [\App\Http\Controllers\Api\PortalGiftCardController::class, 'resend'])->middleware('throttle:6,10,gift-resend')->whereUuid('giftCard');
    });

    Route::middleware('module:packages')->group(function () {
        Route::get('/shop', [PortalShopController::class, 'index']);
        Route::post('/shop/packages/{plan}', [PortalShopController::class, 'buy'])->middleware('plan:portal');
        Route::post('/shop/packages/{plan}/coupon', [PortalShopController::class, 'quote'])->middleware('throttle:20,1');
    });

    Route::middleware('module:booking')->group(function () {
        Route::get('/catalog', [PortalController::class, 'catalog']);
        Route::get('/availability', [PortalController::class, 'portalAvailability']);
        Route::post('/appointments', [PortalController::class, 'book'])->middleware('plan:portal');
        Route::post('/holds', [PortalController::class, 'hold'])->middleware(['plan:portal', 'throttle:30,1']);
        Route::post('/appointments/{appointment}/confirm', [PortalController::class, 'confirm']);
        Route::post('/appointments/{appointment}/cancel', [PortalController::class, 'cancel']);
        Route::post('/appointments/{appointment}/reschedule', [PortalController::class, 'move'])->middleware('plan:portal');

        Route::get('/payment-links', [PortalController::class, 'paymentLinks']);
        Route::post('/payment-links/{link}/cancel', [PortalController::class, 'cancelPaymentLink']);

        Route::get('/waitlist', [PortalController::class, 'waitlist']);
        Route::post('/waitlist', [PortalController::class, 'joinWaitlist'])->middleware('plan:portal');
        Route::delete('/waitlist/{entry}', [PortalController::class, 'leaveWaitlist']);
    });

    Route::get('/availability/days', [PortalController::class, 'portalDays'])->middleware('module:booking');
    Route::get('/dependents', [PortalController::class, 'dependentsWithControls']);
});

Route::prefix('kiosk')->middleware('throttle:60,1')->group(function () {
    Route::get('/{code}', [WalkinController::class, 'kioskInfo']);
    Route::get('/{code}/choices', [WalkinController::class, 'kioskChoices']);
    Route::post('/{code}/lookup', [WalkinController::class, 'kioskLookup']);
    Route::post('/{code}/queue', [WalkinController::class, 'kioskRegister'])->middleware('throttle:15,1');
});

Route::middleware(['auth:sanctum', 'staff', 'throttle:account', 'plan', 'idempotent'])->group(function () {
    Route::post('/subscriptions/subscribe', [SubscriptionController::class, 'subscribe']);
    Route::put('/account/password', [\App\Http\Controllers\Api\AccountPasswordController::class, 'update'])->middleware('throttle:10,1');
    Route::get('/account/devices', [\App\Http\Controllers\Api\AccountDeviceController::class, 'index']);
    Route::get('/account/profile', [\App\Http\Controllers\Api\AccountDeviceController::class, 'profile']);
    Route::delete('/account/devices/{device}', [\App\Http\Controllers\Api\AccountDeviceController::class, 'destroy'])->whereUuid('device');
    Route::get('/billing', [\App\Http\Controllers\Api\BillingController::class, 'show']);
    Route::post('/billing/conversion', [\App\Http\Controllers\Api\BillingController::class, 'conversion'])->middleware('throttle:20,1');
    Route::post('/billing/card', [\App\Http\Controllers\Api\BillingController::class, 'card'])->middleware('throttle:20,1');
    Route::post('/billing/pay', [\App\Http\Controllers\Api\BillingController::class, 'pay'])->middleware('throttle:20,1');
    Route::post('/billing/activate', [\App\Http\Controllers\Api\BillingController::class, 'activate'])->middleware('throttle:20,1');
    Route::post('/billing/culqi', [\App\Http\Controllers\Api\BillingController::class, 'confirm'])->middleware('throttle:20,1');
    Route::post('/billing/plan', [\App\Http\Controllers\Api\BillingController::class, 'change'])->middleware('throttle:20,1');
    Route::post('/billing/plan/preview', [\App\Http\Controllers\Api\BillingController::class, 'preview'])->middleware('throttle:60,1');
    Route::post('/billing/plan/cancel', [\App\Http\Controllers\Api\BillingController::class, 'cancelPending'])->middleware('throttle:20,1');
    Route::post('/billing/addons/preview', [\App\Http\Controllers\Api\BillingController::class, 'addonPreview'])->middleware('throttle:60,1');
    Route::post('/billing/addons', [\App\Http\Controllers\Api\BillingController::class, 'addAddon'])->middleware('throttle:20,1');
    Route::delete('/billing/addons/{addon}', [\App\Http\Controllers\Api\BillingController::class, 'removeAddon'])->whereUuid('addon')->middleware('throttle:20,1');
    Route::post('/billing/addons/{addon}/keep', [\App\Http\Controllers\Api\BillingController::class, 'keepAddon'])->whereUuid('addon')->middleware('throttle:20,1');
    Route::put('/billing/details', [\App\Http\Controllers\Api\BillingController::class, 'details'])->middleware('throttle:20,1');
    Route::get('/billing/exports', [\App\Http\Controllers\Api\BillingController::class, 'exports']);
    Route::post('/billing/exports', [\App\Http\Controllers\Api\BillingController::class, 'requestExport'])->middleware('throttle:5,1');
    Route::get('/help/articles', [\App\Http\Controllers\Api\PlanOperationsController::class, 'publishedHelp']);
    Route::post('/billing/cancel-card', [\App\Http\Controllers\Api\BillingController::class, 'cancelCard']);
    Route::post('/billing/coupon', [\App\Http\Controllers\Api\BillingController::class, 'coupon'])->middleware('throttle:10,1');
    Route::post('/billing/cancel', [\App\Http\Controllers\Api\BillingController::class, 'requestCancel'])->middleware('throttle:10,1');
    Route::post('/billing/resume', [\App\Http\Controllers\Api\BillingController::class, 'resumeCancel'])->middleware('throttle:10,1');
    Route::get('/billing/invoices/{invoice}/receipt', [\App\Http\Controllers\Api\BillingController::class, 'receipt'])->whereUuid('invoice');
    Route::get('/billing/export',[\App\Http\Controllers\Api\BillingController::class, 'exportAll'])->middleware('throttle:5,1');
    Route::get('/billing/transfer', [\App\Http\Controllers\Api\BillingController::class, 'transferOptions']);
    Route::post('/billing/transfer', [\App\Http\Controllers\Api\BillingController::class, 'transfer'])->middleware('throttle:10,1');
    Route::get('/billing/transfers/{id}/voucher', [\App\Http\Controllers\Api\BillingController::class, 'transferVoucher'])->whereUuid('id');

    Route::get('/wallet', [\App\Http\Controllers\Api\WalletController::class, 'show'])->middleware('perm:wallet.view');
    Route::get('/wallet/moves', [\App\Http\Controllers\Api\WalletController::class, 'moves'])->middleware('perm:wallet.view');
    Route::put('/wallet/settings', [\App\Http\Controllers\Api\WalletController::class, 'settings'])->middleware('perm:wallet.topup');
    Route::get('/wallet/transfer', [\App\Http\Controllers\Api\WalletController::class, 'transferOptions'])->middleware('perm:wallet.topup');
    Route::post('/wallet/topups', [\App\Http\Controllers\Api\WalletController::class, 'topup'])->middleware(['perm:wallet.topup', 'throttle:20,1,wallet-topups']);
    Route::post('/wallet/topups/{payment}/confirm', [\App\Http\Controllers\Api\WalletController::class, 'confirm'])->middleware(['perm:wallet.topup', 'throttle:20,1,wallet-confirm'])->whereUuid('payment');
    Route::post('/wallet/quote', [\App\Http\Controllers\Api\WalletController::class, 'quote'])->middleware(['perm:messages.create', 'throttle:60,1,wallet-quote']);

    Route::get('/type-documents', [TypeDocumentController::class, 'index']);
    Route::get('/users', [UserController::class, 'index'])->middleware('perm:users.view');

    Route::get('/home', [\App\Http\Controllers\Api\HomeController::class, 'show']);
    Route::get('/home/menu', [\App\Http\Controllers\Api\HomeController::class, 'menu']);
    Route::get('/home/growth', [\App\Http\Controllers\Api\HomeController::class, 'growth']);
    Route::put('/home/goal', [\App\Http\Controllers\Api\HomeController::class, 'goal']);
    Route::get('/push', [\App\Http\Controllers\Api\PushController::class, 'show']);
    Route::post('/push', [\App\Http\Controllers\Api\PushController::class, 'store'])->middleware('throttle:30,1,push-save');
    Route::delete('/push', [\App\Http\Controllers\Api\PushController::class, 'destroy']);
    Route::post('/push/test', [\App\Http\Controllers\Api\PushController::class, 'test'])->middleware('throttle:10,1,push-test');
    Route::get('/notifications', [\App\Http\Controllers\Api\NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [\App\Http\Controllers\Api\NotificationController::class, 'readAll']);
    Route::get('/notifications/settings', [\App\Http\Controllers\Api\NotificationController::class, 'settings']);
    Route::put('/notifications/settings', [\App\Http\Controllers\Api\NotificationController::class, 'saveSettings']);
    Route::post('/notifications/{notification}/read', [\App\Http\Controllers\Api\NotificationController::class, 'read']);

    Route::get('/support/tickets', [\App\Http\Controllers\Api\SupportController::class, 'index']);
    Route::post('/support/tickets', [\App\Http\Controllers\Api\SupportController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/support/tickets/{ticket}', [\App\Http\Controllers\Api\SupportController::class, 'show'])->whereUuid('ticket');
    Route::post('/support/tickets/{ticket}/messages', [\App\Http\Controllers\Api\SupportController::class, 'reply'])->whereUuid('ticket')->middleware('throttle:30,1');
    Route::put('/support/tickets/{ticket}', [\App\Http\Controllers\Api\SupportController::class, 'update'])->whereUuid('ticket');
    Route::get('/support/tickets/{ticket}/files/{message}', [\App\Http\Controllers\Api\SupportController::class, 'file'])->whereUuid(['ticket', 'message']);
    Route::get('/support/access', [\App\Http\Controllers\Api\SupportController::class, 'access']);
    Route::get('/support/referral', [\App\Http\Controllers\Api\SupportController::class, 'referral']);
    Route::get('/announcements', [\App\Http\Controllers\Api\AnnouncementController::class, 'feed']);
    Route::post('/announcements/{announcement}/dismiss', [\App\Http\Controllers\Api\AnnouncementController::class, 'dismiss'])->whereUuid('announcement');

    Route::apiResource('statuses', StatusController::class)->only(['index']);
    Route::apiResource('statuses', StatusController::class)->only(['store', 'update', 'destroy'])->middleware('perm:settings.edit');

    $guarded = function (string $name, string $controller, string $key, bool $guardView = false, array $except = []) {
        foreach (['view' => ['index', 'show'], 'create' => ['store'], 'edit' => ['update'], 'delete' => ['destroy']] as $action => $methods) {
            $methods = array_values(array_diff($methods, $except));

            if (!$methods) {
                continue;
            }

            $routes = Route::apiResource($name, $controller)->only($methods);

            if ($action !== 'view' || $guardView) {
                $routes->middleware("perm:{$key}.{$action}");
            }
        }
    };

    Route::get('/search', [\App\Http\Controllers\Api\GlobalSearchController::class, 'search']);
    Route::get('/tenant/onboarding', [\App\Http\Controllers\Api\OnboardingController::class, 'show']);
    Route::post('/tenant/onboarding/hide', [\App\Http\Controllers\Api\OnboardingController::class, 'hide']);
    Route::get('/tenant/sample-data', [\App\Http\Controllers\Api\OnboardingController::class, 'sampleStatus'])->middleware('perm:settings.edit');
    Route::post('/tenant/sample-data', [\App\Http\Controllers\Api\OnboardingController::class, 'createSample'])->middleware('perm:settings.edit');
    Route::delete('/tenant/sample-data', [\App\Http\Controllers\Api\OnboardingController::class, 'removeSample'])->middleware('perm:settings.edit');
    Route::get('/branches', [BranchController::class, 'index']);
    Route::post('/branches', [BranchController::class, 'store'])->middleware('perm:branches.create');
    Route::get('/branches/{branch}', [BranchController::class, 'show']);
    Route::put('/branches/{branch}', [BranchController::class, 'update'])->middleware('perm:branches.edit');
    Route::post('/branches/{branch}/status', [BranchController::class, 'changeStatus'])->middleware('perm:branches.edit');
    Route::post('/branches/{branch}/main', [BranchController::class, 'makeMain'])->middleware('perm:branches.edit');
    Route::delete('/branches/{branch}', [BranchController::class, 'destroy'])->middleware('perm:branches.edit');
    Route::put('/branches/{branch}/hours', [BranchController::class, 'updateHours'])->middleware('perm:branches.edit');

    Route::middleware('module:resources')->group(function () {
        Route::get('/rooms', [RoomController::class, 'index']);
        Route::post('/branches/{branch}/rooms', [RoomController::class, 'store'])->middleware('perm:rooms.create');
        Route::put('/rooms/{room}', [RoomController::class, 'update'])->middleware('perm:rooms.edit');
        Route::delete('/rooms/{room}', [RoomController::class, 'destroy'])->middleware('perm:rooms.delete');
    });

    Route::middleware('module:resources')->group(function () {
        Route::post('/rooms/{room}/maintenance', [RoomController::class, 'maintenance'])->middleware('perm:rooms.edit')->whereUuid('room');
    });

    Route::middleware('module:agenda')->group(function () {
        Route::put('/service-categories/{service_category}', [ServiceCategoryController::class, 'update'])->middleware('perm:services.edit')->whereUuid('service_category');
        Route::get('/team-overview', [\App\Http\Controllers\Api\TeamOverviewController::class, 'overview']);
        Route::get('/professionals/{professional}/performance', [\App\Http\Controllers\Api\TeamOverviewController::class, 'performance'])->whereUuid('professional');
    });

    Route::get('/reports', [ReportController::class, 'show'])->middleware('perm:reports.view|reports.own');
    Route::post('/reports/export', [ReportController::class, 'export'])->middleware(['perm:reports.view|reports.own', 'perm:data.export', 'throttle:10,1']);
    Route::get('/reports/exports', [ReportController::class, 'exports'])->middleware('perm:reports.view|reports.own');
    Route::post('/reports/query', [\App\Http\Controllers\Api\ReportBuilderController::class, 'query'])->middleware(['perm:reports.view|reports.own', 'throttle:30,1,reports-query']);
    Route::post('/reports/query/rows', [\App\Http\Controllers\Api\ReportBuilderController::class, 'rows'])->middleware(['perm:reports.view|reports.own', 'throttle:30,1,reports-rows']);

    Route::middleware('module:reports_adv')->group(function () {
        Route::get('/reports/saved', [\App\Http\Controllers\Api\ReportBuilderController::class, 'saved'])->middleware('perm:reports.view|reports.own');
        Route::post('/reports/saved', [\App\Http\Controllers\Api\ReportBuilderController::class, 'storeSaved'])->middleware('perm:reports.view|reports.own');
        Route::put('/reports/saved/{savedReport}', [\App\Http\Controllers\Api\ReportBuilderController::class, 'updateSaved'])->middleware('perm:reports.view|reports.own')->whereUuid('savedReport');
        Route::delete('/reports/saved/{savedReport}', [\App\Http\Controllers\Api\ReportBuilderController::class, 'destroySaved'])->middleware('perm:reports.view|reports.own')->whereUuid('savedReport');
        Route::get('/reports/schedules', [\App\Http\Controllers\Api\ReportBuilderController::class, 'schedules'])->middleware('perm:reports.view');
        Route::post('/reports/schedules', [\App\Http\Controllers\Api\ReportBuilderController::class, 'storeSchedule'])->middleware(['perm:reports.view', 'perm:data.export']);
        Route::put('/reports/schedules/{reportSchedule}', [\App\Http\Controllers\Api\ReportBuilderController::class, 'updateSchedule'])->middleware(['perm:reports.view', 'perm:data.export'])->whereUuid('reportSchedule');
        Route::delete('/reports/schedules/{reportSchedule}', [\App\Http\Controllers\Api\ReportBuilderController::class, 'destroySchedule'])->middleware('perm:reports.view')->whereUuid('reportSchedule');
    });

    Route::get('/tasks', [\App\Http\Controllers\Api\TeamTaskController::class, 'index']);
    Route::put('/tasks/{task}', [\App\Http\Controllers\Api\TeamTaskController::class, 'update'])->whereUuid('task');
    Route::get('/growth/offer', [\App\Http\Controllers\Api\GrowthOfferController::class, 'show'])->middleware('perm:campaigns.view|automations.view');

    Route::middleware('module:automations')->group(function () {
        Route::get('/automations', [AutomationController::class, 'index'])->middleware('perm:automations.view');
        Route::post('/automations', [\App\Http\Controllers\Api\AutomationFlowController::class, 'store'])->middleware('perm:automations.edit');
        Route::get('/automations/options', [\App\Http\Controllers\Api\AutomationFlowController::class, 'options'])->middleware('perm:automations.view');
        Route::get('/automations/recipes', [\App\Http\Controllers\Api\AutomationRecipeController::class, 'index'])->middleware('perm:automations.view');
        Route::post('/automations/recipes/{key}', [\App\Http\Controllers\Api\AutomationRecipeController::class, 'store'])->middleware('perm:automations.edit');
        Route::post('/automations/estimate', [\App\Http\Controllers\Api\AutomationFlowController::class, 'estimate'])->middleware('perm:automations.view');
        Route::get('/automations/{automation}', [\App\Http\Controllers\Api\AutomationFlowController::class, 'show'])->middleware('perm:automations.view')->whereUuid('automation');
        Route::put('/automations/{automation}', [AutomationController::class, 'update'])->middleware('perm:automations.edit');
        Route::put('/automations/{automation}/steps', [\App\Http\Controllers\Api\AutomationFlowController::class, 'save'])->middleware('perm:automations.edit')->whereUuid('automation');
        Route::delete('/automations/{automation}', [\App\Http\Controllers\Api\AutomationFlowController::class, 'destroy'])->middleware('perm:automations.edit')->whereUuid('automation');
        Route::get('/automations/{automation}/stats', [\App\Http\Controllers\Api\AutomationFlowController::class, 'stats'])->middleware('perm:automations.view')->whereUuid('automation');
        Route::post('/automations/{automation}/test', [\App\Http\Controllers\Api\AutomationFlowController::class, 'test'])->middleware(['perm:automations.edit', 'throttle:10,1,automation-test'])->whereUuid('automation');
    });

    Route::middleware('module:blog')->group(function () {
        Route::get('/blog-posts', [\App\Http\Controllers\Api\BlogController::class, 'index'])->middleware('perm:blog.view');
        Route::post('/blog-posts', [\App\Http\Controllers\Api\BlogController::class, 'store'])->middleware('perm:blog.edit');
        Route::post('/blog-posts/images', [\App\Http\Controllers\Api\BlogController::class, 'uploadImage'])->middleware(['perm:blog.edit', 'throttle:60,1']);
        Route::put('/blog-posts/{post}', [\App\Http\Controllers\Api\BlogController::class, 'update'])->middleware('perm:blog.edit')->whereUuid('post');
        Route::delete('/blog-posts/{post}', [\App\Http\Controllers\Api\BlogController::class, 'destroy'])->middleware('perm:blog.edit')->whereUuid('post');
        Route::post('/blog-posts/{post}/cover', [\App\Http\Controllers\Api\BlogController::class, 'uploadCover'])->middleware('perm:blog.edit')->whereUuid('post');
        Route::delete('/blog-posts/{post}/cover', [\App\Http\Controllers\Api\BlogController::class, 'removeCover'])->middleware('perm:blog.edit')->whereUuid('post');
    });

    Route::get('/surveys', [\App\Http\Controllers\Api\SurveyController::class, 'index'])->middleware(['module:surveys', 'perm:surveys.view']);
    Route::get('/surveys/settings', [\App\Http\Controllers\Api\SurveyController::class, 'settings'])->middleware(['module:surveys', 'perm:surveys.view']);
    Route::put('/surveys/settings', [\App\Http\Controllers\Api\SurveyController::class, 'saveSettings'])->middleware(['module:surveys', 'perm:surveys.edit']);
    Route::get('/surveys/{survey}', [\App\Http\Controllers\Api\SurveyController::class, 'show'])->middleware(['module:surveys', 'perm:surveys.view'])->whereUuid('survey');
    Route::put('/surveys/{survey}/recovery', [\App\Http\Controllers\Api\SurveyController::class, 'followUp'])->middleware(['module:surveys', 'perm:surveys.edit'])->whereUuid('survey');
    Route::put('/surveys/{survey}/publish', [\App\Http\Controllers\Api\SurveyController::class, 'publish'])->middleware(['module:surveys', 'perm:surveys.edit'])->whereUuid('survey');
    Route::put('/surveys/{survey}/reply', [\App\Http\Controllers\Api\SurveyController::class, 'reply'])->middleware(['module:surveys', 'perm:surveys.edit'])->whereUuid('survey');

    Route::middleware('module:walkin')->group(function () {
        Route::get('/walkins', [WalkinController::class, 'index'])->middleware('perm:walkin.view');
        Route::get('/walkins/choices', [WalkinController::class, 'choices'])->middleware('perm:walkin.view');
        Route::post('/walkins', [WalkinController::class, 'store'])->middleware('perm:walkin.create');
        Route::put('/walkins/{walkin}', [WalkinController::class, 'update'])->middleware('perm:walkin.edit');
        Route::get('/walkins/{walkin}/options', [WalkinController::class, 'options'])->middleware('perm:walkin.edit');
        Route::post('/walkins/{walkin}/serve', [WalkinController::class, 'serve'])->middleware('perm:walkin.edit');
        Route::post('/walkins/{walkin}/status', [WalkinController::class, 'changeStatus'])->middleware('perm:walkin.edit');
    });

    Route::middleware('module:classes')->group(function () {
        Route::get('/classes', [\App\Http\Controllers\Api\ClassSessionController::class, 'index'])->middleware('perm:classes.view');
        Route::post('/classes', [\App\Http\Controllers\Api\ClassSessionController::class, 'store'])->middleware('perm:classes.create');
        Route::get('/classes/{class}', [\App\Http\Controllers\Api\ClassSessionController::class, 'show'])->middleware('perm:classes.view');
        Route::put('/classes/{class}', [\App\Http\Controllers\Api\ClassSessionController::class, 'update'])->middleware('perm:classes.create');
        Route::post('/classes/{class}/cancel', [\App\Http\Controllers\Api\ClassSessionController::class, 'cancel'])->middleware('perm:classes.cancel');
        Route::post('/classes/{class}/enrollments', [\App\Http\Controllers\Api\ClassSessionController::class, 'enroll'])->middleware('perm:classes.edit');
        Route::post('/classes/{class}/attend-all', [\App\Http\Controllers\Api\ClassSessionController::class, 'attendAll'])->middleware('perm:classes.edit');
        Route::post('/class-enrollments/{enrollment}/leave', [\App\Http\Controllers\Api\ClassSessionController::class, 'leave'])->middleware('perm:classes.edit');
        Route::post('/class-enrollments/{enrollment}/promote', [\App\Http\Controllers\Api\ClassSessionController::class, 'promote'])->middleware('perm:classes.edit');
        Route::post('/class-enrollments/{enrollment}/attendance', [\App\Http\Controllers\Api\ClassSessionController::class, 'attendance'])->middleware('perm:classes.edit');
        Route::post('/class-enrollments/{enrollment}/charge', [\App\Http\Controllers\Api\ClassSessionController::class, 'charge'])->middleware('perm:classes.edit');
        Route::post('/class-enrollments/{enrollment}/package', [\App\Http\Controllers\Api\ClassSessionController::class, 'usePackage'])->middleware('perm:classes.edit');
    });

    Route::middleware('module:agenda')->group(function () use ($guarded) {
        $guarded('specialties', SpecialtyController::class, 'professionals');
        Route::get('/services/next-code', [ServiceController::class, 'nextCode'])->middleware('perm:services.create');
        $guarded('services', ServiceController::class, 'services', false, ['show']);
        Route::get('/off-peak-prices', [\App\Http\Controllers\Api\OffPeakPriceController::class, 'index'])->middleware('perm:services.view');
        Route::post('/off-peak-prices', [\App\Http\Controllers\Api\OffPeakPriceController::class, 'store'])->middleware('perm:services.edit');
        Route::put('/off-peak-prices/{rule}', [\App\Http\Controllers\Api\OffPeakPriceController::class, 'update'])->middleware('perm:services.edit')->whereUuid('rule');
        Route::delete('/off-peak-prices/{rule}', [\App\Http\Controllers\Api\OffPeakPriceController::class, 'destroy'])->middleware('perm:services.edit')->whereUuid('rule');
        Route::get('/services/{service}/impact', [ServiceController::class, 'impact'])->middleware('perm:services.edit|services.delete');
        $guarded('service-categories', ServiceCategoryController::class, 'services', false, ['show', 'update', 'destroy']);
        $guarded('professionals', ProfessionalController::class, 'professionals');
        Route::get('/schedules', [ProfessionalScheduleController::class, 'index'])->middleware('perm:schedules.view');
        Route::patch('/schedules/{schedule}', [ProfessionalScheduleController::class, 'moveRange'])->middleware('perm:schedules.edit')->whereUuid('schedule');
        Route::get('/professionals/{professional}/transfer-preview', [ProfessionalController::class, 'transferPreview'])->middleware('perm:professionals.edit')->whereUuid('professional');
        Route::get('/professionals/{professional}/signature', [ProfessionalSignatureController::class, 'show'])->middleware('perm:professionals.view');
        Route::post('/professionals/{professional}/signature', [ProfessionalSignatureController::class, 'store'])->middleware('perm:professionals.edit');
        Route::delete('/professionals/{professional}/signature', [ProfessionalSignatureController::class, 'destroy'])->middleware('perm:professionals.edit');
        Route::get('/professionals/{professional}/photo', [\App\Http\Controllers\Api\ProfessionalPhotoController::class, 'show'])->middleware('perm:professionals.view');
        Route::post('/professionals/{professional}/photo', [\App\Http\Controllers\Api\ProfessionalPhotoController::class, 'store'])->middleware('perm:professionals.edit');
        Route::delete('/professionals/{professional}/photo', [\App\Http\Controllers\Api\ProfessionalPhotoController::class, 'destroy'])->middleware('perm:professionals.edit');
        Route::get('/professionals/{professional}/schedule', [ProfessionalScheduleController::class, 'show']);
        Route::put('/professionals/{professional}/schedule', [ProfessionalScheduleController::class, 'update'])->middleware('perm:schedules.edit');
        Route::get('/availability-blocks/options', [AvailabilityBlockController::class, 'options']);
        Route::get('/availability-blocks/affected', [AvailabilityBlockController::class, 'affected']);
        Route::post('/availability-blocks/{id}/notify-customers', [AvailabilityBlockController::class, 'notifyCustomers'])->middleware('perm:blocks.edit');
        $guarded('availability-blocks', AvailabilityBlockController::class, 'blocks');

        Route::post('/holidays/national', [HolidayController::class, 'loadNational'])->middleware('perm:holidays.create');
        Route::get('/holidays/affected', [HolidayController::class, 'affected']);
        Route::post('/holidays/bulk-delete', [HolidayController::class, 'bulkDestroy'])->middleware('perm:holidays.delete');
        $guarded('holidays', HolidayController::class, 'holidays');

        Route::middleware('perm:agenda.view')->group(function () {
            Route::get('/appointments/availability', [AppointmentController::class, 'availability']);
            Route::get('/appointments/context', [AppointmentController::class, 'context']);
            Route::get('/appointments/day', [AppointmentController::class, 'day']);
            Route::get('/appointments/range', [AppointmentController::class, 'range']);
        });
        Route::get('/appointments/metrics', [AppointmentController::class, 'metrics'])->middleware('perm:attention.view');
        Route::get('/appointments/customer-notes', [AppointmentController::class, 'customerNotes'])->middleware('perm:agenda.create');

        Route::match(['get', 'post'], '/appointments/customer-duplicates', [AppointmentController::class, 'customerDuplicates'])->middleware('perm:customers.create');
        Route::post('/appointments/customer-consent', [AppointmentController::class, 'customerConsent'])->middleware('perm:customers.create');
        Route::post('/appointments/{appointment}/waive-penalty', [AppointmentController::class, 'waivePenalty'])->middleware('perm:sales.delete')->whereUuid('appointment');

        Route::get('/dashboard', [\App\Http\Controllers\Api\DashboardController::class, 'show']);
        $guarded('appointments', AppointmentController::class, 'agenda', true, ['destroy']);
        Route::post('/appointments/bulk-status', [AppointmentController::class, 'bulkStatus'])->middleware('perm:agenda.confirm|agenda.cancel|agenda.noshow');
        Route::post('/appointments/bulk-reschedule', [AppointmentController::class, 'bulkReschedule'])->middleware('perm:agenda.edit');
        Route::post('/appointments/{appointment}/status', [AppointmentController::class, 'changeStatus'])->middleware('perm:agenda.confirm|agenda.checkin|agenda.start|agenda.complete|agenda.noshow|agenda.cancel');
        Route::post('/appointments/{appointment}/remind', [AppointmentController::class, 'remind'])->middleware('perm:agenda.confirm');
        Route::post('/appointments/{appointment}/undo-no-show', [AppointmentController::class, 'undoNoShow'])->middleware('perm:agenda.noshow');
        Route::post('/appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])->middleware('perm:agenda.edit');
        Route::post('/appointments/{appointment}/room', [AppointmentController::class, 'changeRoom'])->middleware('perm:agenda.edit');
        Route::post('/appointments/{appointment}/timing', [AppointmentController::class, 'correctTiming'])->middleware('perm:agenda.edit');
        Route::get('/appointments/{appointment}/running-late', [\App\Http\Controllers\Api\AppointmentDelayController::class, 'preview'])->middleware('perm:agenda.edit')->whereUuid('appointment');
        Route::post('/appointments/{appointment}/running-late', [\App\Http\Controllers\Api\AppointmentDelayController::class, 'notify'])->middleware('perm:agenda.edit')->whereUuid('appointment');
        Route::post('/appointments/series', [AppointmentController::class, 'series'])->middleware('perm:agenda.create');

        Route::get('/waitlist', [WaitlistController::class, 'index'])->middleware('perm:waitlist.view');
        Route::post('/waitlist', [WaitlistController::class, 'store'])->middleware('perm:waitlist.create');
        Route::put('/waitlist/{entry}', [WaitlistController::class, 'update'])->middleware('perm:waitlist.edit');
        Route::post('/waitlist/{entry}/status', [WaitlistController::class, 'changeStatus'])->middleware('perm:waitlist.edit');
        Route::get('/waitlist/{entry}/slots', [WaitlistController::class, 'slots'])->middleware('perm:waitlist.view');

        Route::get('/recalls', [RecallController::class, 'index'])->middleware('perm:recalls.view');
        Route::get('/recalls/summary', [RecallController::class, 'summary'])->middleware('perm:recalls.view');
        Route::post('/recalls', [RecallController::class, 'store'])->middleware('perm:recalls.create');
        Route::put('/recalls/{recall}', [RecallController::class, 'update'])->middleware('perm:recalls.edit');
        Route::post('/recalls/{recall}/status', [RecallController::class, 'changeStatus'])->middleware('perm:recalls.edit');
    });

    Route::middleware('module:records')->group(function () use ($guarded) {
        $guarded('record-templates', RecordTemplateController::class, 'record_templates', false, ['show']);
        Route::get('/appointments/{appointment}/record', [CareRecordController::class, 'forAppointment'])->middleware('perm:records.view');
        Route::put('/appointments/{appointment}/record', [CareRecordController::class, 'save'])->middleware('perm:records.edit');
        Route::post('/appointments/{appointment}/record/refresh-template', [CareRecordController::class, 'refreshTemplate'])->middleware('perm:records.edit');
        Route::get('/care-records', [CareRecordController::class, 'index'])->middleware('perm:records.view');
        Route::get('/care-records/{careRecord}', [CareRecordController::class, 'show'])->middleware('perm:records.view');
        Route::post('/care-records/{careRecord}/addenda', [CareRecordController::class, 'addAddendum'])->middleware('perm:records.edit');
        Route::post('/care-records/{careRecord}/emergency-access', [CareRecordController::class, 'emergencyAccess'])->middleware('perm:records.emergency');
        Route::get('/care-records/{careRecord}/pdf', [CareRecordController::class, 'pdf'])->middleware('perm:records.view');
        Route::get('/care-records/{careRecord}/customer-signature', [CareRecordController::class, 'customerSignature'])->whereUuid('careRecord')->middleware('perm:records.view');
        Route::put('/care-records/{careRecord}/customer-signature', [CareRecordController::class, 'saveCustomerSignature'])->whereUuid('careRecord')->middleware(['perm:records.edit', 'throttle:30,1']);
        Route::delete('/care-records/{careRecord}/customer-signature', [CareRecordController::class, 'removeCustomerSignature'])->whereUuid('careRecord')->middleware('perm:records.edit');
        Route::post('/care-records/{careRecord}/share', [CareRecordController::class, 'share'])->middleware('perm:records.edit');
        Route::get('/customers/{customer}/history-pdf', [CareRecordController::class, 'historyPdf'])->middleware('perm:records.view')->whereUuid('customer');
        Route::post('/care-records/{careRecord}/files', [CareRecordController::class, 'uploadFile'])->middleware(['perm:records.edit', 'throttle:30,1']);
        Route::get('/care-records/{careRecord}/files/{recordFile}/link', [CareRecordController::class, 'fileLink'])->middleware('perm:records.view');
        Route::delete('/care-records/{careRecord}/files/{recordFile}', [CareRecordController::class, 'deleteFile'])->middleware('perm:records.edit');
        Route::get('/record-sheet-templates', [CareRecordController::class, 'sheetTemplates'])->middleware('perm:records.edit');
        Route::post('/record-sheets', [CareRecordController::class, 'storeLoose'])->middleware('perm:records.edit');
        Route::get('/record-sheets/{careRecord}', [CareRecordController::class, 'sheet'])->middleware('perm:records.view')->whereUuid('careRecord');
        Route::put('/record-sheets/{careRecord}', [CareRecordController::class, 'saveSheet'])->middleware('perm:records.edit')->whereUuid('careRecord');
    });

    Route::middleware('module:commissions')->group(function () {
        Route::get('/commissions', [\App\Http\Controllers\Api\CommissionController::class, 'index'])->middleware('perm:commissions.view');
        Route::post('/commissions/transition', [\App\Http\Controllers\Api\CommissionController::class, 'transition'])->middleware('perm:commissions.approve|commissions.pay');
        Route::post('/commissions/recalculate', [\App\Http\Controllers\Api\CommissionController::class, 'recalculate'])->middleware('perm:commissions.calculate');
        Route::get('/commission-rules', [\App\Http\Controllers\Api\CommissionRuleController::class, 'index'])->middleware('perm:commissions.view');
        Route::get('/professionals/{professional}/commissions', [\App\Http\Controllers\Api\CommissionRuleController::class, 'professional'])->whereUuid('professional');
        Route::get('/commission-rules/preview',[\App\Http\Controllers\Api\CommissionRuleController::class, 'preview'])->middleware('perm:commissions.view');
        Route::post('/commission-rules', [\App\Http\Controllers\Api\CommissionRuleController::class, 'store'])->middleware('perm:commissions.rules');
        Route::put('/commission-rules/{rule}', [\App\Http\Controllers\Api\CommissionRuleController::class, 'update'])->middleware('perm:commissions.rules')->whereUuid('rule');
        Route::delete('/commission-rules/{rule}', [\App\Http\Controllers\Api\CommissionRuleController::class, 'destroy'])->middleware('perm:commissions.rules')->whereUuid('rule');
    });

    Route::middleware('module:pos')->group(function () use ($guarded) {
        Route::get('/cash', [CashController::class, 'index'])->middleware('perm:cash.view');
        Route::get('/cash/online', [CashController::class, 'online'])->middleware('perm:cash.view');
        Route::get('/cash/reconciliation', [\App\Http\Controllers\Api\ReconciliationController::class, 'index'])->middleware('perm:cash.view');
        Route::post('/cash/reconciliation', [\App\Http\Controllers\Api\ReconciliationController::class, 'mark'])->middleware('perm:cash.approve');
        Route::post('/cash/reconciliation/undo', [\App\Http\Controllers\Api\ReconciliationController::class, 'unmark'])->middleware('perm:cash.approve');
        Route::post('/cash/registers', [CashController::class, 'storeRegister'])->middleware('perm:cash.create');
        Route::put('/cash/registers/{register}', [CashController::class, 'updateRegister'])->middleware('perm:cash.create');
        Route::post('/cash/registers/{register}/open', [CashController::class, 'open'])->middleware('perm:cash.edit');
        Route::get('/cash/sessions/{session}', [CashController::class, 'show'])->middleware('perm:cash.view');
        Route::post('/cash/sessions/{session}/movements', [CashController::class, 'move'])->middleware('perm:cash.edit');
        Route::post('/cash/sessions/{session}/close', [CashController::class, 'close'])->middleware('perm:cash.edit');
        Route::post('/cash/sessions/{session}/review', [CashController::class, 'review'])->middleware('perm:cash.approve');
        Route::post('/cash/sessions/{session}/reopen', [CashController::class, 'reopen'])->middleware('perm:cash.approve');

        Route::get('/appointments/{appointment}/sale', [AppointmentSaleController::class, 'forAppointment'])->middleware('perm:sales.create|sales.view');
        Route::post('/appointments/{appointment}/charge', [AppointmentSaleController::class, 'charge'])->middleware(['perm:sales.create', 'gift-guess']);
        Route::post('/appointments/{appointment}/invoice', [AppointmentSaleController::class, 'issueInvoice'])->middleware('perm:sales.create');

        Route::get('/ruc/{ruc}', [\App\Http\Controllers\Api\RucController::class, 'show'])->where('ruc', '\d{11}')->middleware(['perm:sales.create', 'throttle:30,1,ruc']);
        Route::get('/sales', [SalesController::class, 'index'])->middleware('perm:sales.view');
        Route::get('/sales/{sale}', [SalesController::class, 'show'])->middleware('perm:sales.view');
        Route::get('/sales/{sale}/next-visit', [\App\Http\Controllers\Api\NextVisitController::class, 'show'])->middleware(['perm:agenda.create', 'module:agenda'])->whereUuid('sale');
        Route::get('/sales/{sale}/receipt-pdf', [SalesController::class, 'receiptPdf'])->middleware('perm:sales.view')->whereUuid('sale');
        Route::post('/sales/{sale}/void', [SalesController::class, 'void'])->middleware('perm:sales.delete');
        Route::get('/invoices', [\App\Http\Controllers\Api\InvoiceController::class, 'index'])->middleware('perm:sales.view');
        Route::post('/invoices/{invoice}/resend', [\App\Http\Controllers\Api\InvoiceController::class, 'resend'])->middleware('perm:sales.create');
        Route::post('/invoices/{invoice}/void', [\App\Http\Controllers\Api\InvoiceController::class, 'void'])->middleware('perm:sales.delete');
        Route::post('/sales/{sale}/refunds', [SalesController::class, 'refund'])->middleware('perm:sales.refund');
        Route::post('/sales/{sale}/refunds/finish', [SalesController::class, 'finishRefund'])->middleware('perm:sales.refund');
        Route::post('/refund-requests/{refundRequest}/approve', [SalesController::class, 'approveRefund'])->middleware('perm:sales.approve');
        Route::post('/refund-requests/{refundRequest}/reject', [SalesController::class, 'rejectRefund'])->middleware('perm:sales.approve');
        Route::get('/payments', [SalesController::class, 'payments'])->middleware('perm:payments.view');

        $guarded('coupons', CouponController::class, 'coupons', true, ['show']);
        Route::get('/coupons/{coupon}/uses', [CouponController::class, 'uses'])->whereUuid('coupon')->middleware('perm:coupons.view');
        Route::post('/coupons/{coupon}/send', [CouponController::class, 'send'])->whereUuid('coupon')->middleware(['perm:coupons.edit', 'throttle:10,1']);
        Route::get('/pos', [PosController::class, 'board'])->middleware('perm:pos.view');
        Route::post('/pos/preview', [PosController::class, 'preview'])->middleware('perm:pos.view');
        Route::get('/pos/customers/{customer}/summary', [PosController::class, 'customerSummary'])->whereUuid('customer')->middleware('perm:pos.view');
        Route::post('/pos/discount-approval', [PosController::class, 'approveDiscount'])->middleware(['perm:pos.create|pos.edit', 'throttle:6,1']);
        Route::post('/pos/sales', [PosController::class, 'createSale'])->middleware('perm:pos.create');
        Route::get('/pos/sales/{sale}', [PosController::class, 'showSale'])->middleware('perm:pos.view');
        Route::put('/pos/sales/{sale}', [PosController::class, 'updateSale'])->middleware('perm:pos.edit');
        Route::get('/pos/walk-in', [PosController::class, 'walkInOptions'])->middleware('perm:agenda.create');
        Route::post('/pos/walk-in', [PosController::class, 'walkIn'])->middleware(['perm:agenda.create', 'module:agenda']);
        Route::get('/sales/{sale}/charge', [PosController::class, 'chargeShow'])->middleware('perm:sales.create|sales.view');
        Route::post('/sales/{sale}/pay', [PosController::class, 'pay'])->middleware(['perm:sales.create', 'gift-guess']);
        Route::post('/sales/{sale}/invoice', [PosController::class, 'invoice'])->middleware('perm:sales.create');

        Route::post('/appointments/{appointment}/link', [AppointmentSaleController::class, 'link'])->middleware('perm:sales.create');
        Route::post('/sales/{sale}/links', [PaymentController::class, 'createForSale'])->middleware('perm:sales.create');
        Route::get('/payment-links', [PaymentController::class, 'index'])->middleware('perm:sales.view');
        Route::post('/payment-links/{link}/cancel', [PaymentController::class, 'cancel'])->middleware('perm:sales.create');
        Route::get('/integrations', [PaymentController::class, 'integrations']);
        Route::put('/integrations/payments', [PaymentController::class, 'savePayments']);
        Route::post('/integrations/payments/test', [PaymentController::class, 'test']);
        Route::get('/integrations/invoicing', [\App\Http\Controllers\Api\InvoicingSettingsController::class, 'show']);
        Route::put('/integrations/invoicing', [\App\Http\Controllers\Api\InvoicingSettingsController::class, 'save']);
        Route::post('/integrations/invoicing/test', [\App\Http\Controllers\Api\InvoicingSettingsController::class, 'test']);
        Route::put('/integrations/invoicing/series', [\App\Http\Controllers\Api\InvoicingSettingsController::class, 'saveSeries']);
        Route::put('/integrations/invoicing/series/number', [\App\Http\Controllers\Api\InvoicingSettingsController::class, 'saveNumber']);
        Route::get('/integrations/transfer', [\App\Http\Controllers\Api\PaymentVoucherController::class, 'settings']);
        Route::put('/integrations/transfer', [\App\Http\Controllers\Api\PaymentVoucherController::class, 'saveSettings']);
        Route::get('/payment-vouchers', [\App\Http\Controllers\Api\PaymentVoucherController::class, 'index'])->middleware('perm:payments.review');
        Route::post('/payment-vouchers/{voucher}/approve', [\App\Http\Controllers\Api\PaymentVoucherController::class, 'approve'])->middleware('perm:payments.review')->whereUuid('voucher');
        Route::post('/payment-vouchers/{voucher}/reject', [\App\Http\Controllers\Api\PaymentVoucherController::class, 'reject'])->middleware('perm:payments.review')->whereUuid('voucher');
        Route::get('/payment-vouchers/{voucher}/file', [\App\Http\Controllers\Api\PaymentVoucherController::class, 'file'])->middleware('perm:payments.review')->whereUuid('voucher');
        Route::put('/payment-qr/{method}', [PaymentController::class, 'saveQr']);
        Route::delete('/payment-qr/{method}', [PaymentController::class, 'deleteQr']);
    });

    Route::post('/data-exports', [DataExportController::class, 'store'])->middleware(['perm:data.export', 'throttle:60,1']);
    Route::post('/data-exports/pdf', [DataExportController::class, 'pdf'])->middleware(['perm:data.export', 'throttle:20,1']);
    Route::get('/data-exports', [DataExportController::class, 'index']);
    Route::get('/backups', [BackupController::class, 'index'])->middleware('perm:backups.manage');
    Route::post('/backups', [BackupController::class, 'store'])->middleware(['perm:backups.manage', 'throttle:5,1', 'idempotent']);
    Route::post('/backups/{backup}/restore', [BackupController::class, 'restore'])->middleware(['perm:backups.manage', 'throttle:5,1', 'idempotent'])->whereUuid('backup');
    Route::delete('/backups/{backup}', [BackupController::class, 'destroy'])->middleware('perm:backups.manage')->whereUuid('backup');
    Route::get('/messages', [MessageController::class, 'index'])->middleware('perm:messages.view');
    Route::post('/messages', [MessageController::class, 'store'])->middleware('perm:messages.create');
    Route::post('/messages/process', [MessageController::class, 'process'])->middleware('perm:messages.view');
    Route::put('/messages/{message}', [MessageController::class, 'update'])->middleware('perm:messages.edit');
    Route::post('/messages/{message}/cancel', [MessageController::class, 'cancel'])->middleware('perm:messages.edit');
    Route::post('/messages/{message}/retry', [MessageController::class, 'retry'])->middleware('perm:messages.edit');
    Route::get('/messaging/settings', [MessageController::class, 'settings']);
    Route::put('/messaging/email', [MessageController::class, 'saveEmail']);
    Route::delete('/messaging/email', [MessageController::class, 'removeEmail']);
    Route::post('/messaging/email/test', [MessageController::class, 'testEmail']);
    Route::get('/messaging/email/bounces', [\App\Http\Controllers\Api\SmsSettingsController::class, 'bounces']);
    Route::delete('/messaging/email/bounces/{suppression}', [\App\Http\Controllers\Api\SmsSettingsController::class, 'forgive'])->whereUuid('suppression');
    Route::get('/integrations/sms', [\App\Http\Controllers\Api\SmsSettingsController::class, 'show']);
    Route::put('/integrations/sms', [\App\Http\Controllers\Api\SmsSettingsController::class, 'save']);
    Route::delete('/integrations/sms', [\App\Http\Controllers\Api\SmsSettingsController::class, 'destroy']);
    Route::post('/integrations/sms/test', [\App\Http\Controllers\Api\SmsSettingsController::class, 'test'])->middleware('throttle:10,1');
    Route::put('/messaging/notices/{kind}', [MessageController::class, 'saveNotice']);
    Route::post('/messaging/notices/{kind}/reset', [MessageController::class, 'resetNotice']);
    Route::put('/messaging/design', [MessageController::class, 'saveDesign']);
    Route::post('/messaging/design/logo', [MessageController::class, 'uploadLogo']);
    Route::delete('/messaging/design/logo', [MessageController::class, 'removeLogo']);
    Route::post('/messaging/preview', [MessageController::class, 'preview']);
    Route::get('/messaging/whatsapp', [\App\Http\Controllers\Api\WhatsAppController::class, 'settings']);
    Route::put('/messaging/whatsapp', [\App\Http\Controllers\Api\WhatsAppController::class, 'save']);
    Route::delete('/messaging/whatsapp', [\App\Http\Controllers\Api\WhatsAppController::class, 'remove']);
    Route::post('/messaging/whatsapp/test', [\App\Http\Controllers\Api\WhatsAppController::class, 'test']);
    Route::put('/messaging/whatsapp/rules', [\App\Http\Controllers\Api\WhatsAppController::class, 'saveRules']);
    Route::get('/whatsapp/conversations', [\App\Http\Controllers\Api\WhatsAppController::class, 'conversations'])->middleware('perm:messages.view|messages.own');
    Route::get('/whatsapp/conversations/{conversation}', [\App\Http\Controllers\Api\WhatsAppController::class, 'conversation'])->middleware('perm:messages.view|messages.own')->whereUuid('conversation');
    Route::put('/whatsapp/conversations/{conversation}', [\App\Http\Controllers\Api\InboxController::class, 'update'])->middleware('perm:messages.reply')->whereUuid('conversation');
    Route::post('/whatsapp/conversations/{conversation}/notes', [\App\Http\Controllers\Api\InboxController::class, 'note'])->middleware(['perm:messages.reply', 'throttle:60,1,inbox-notes'])->whereUuid('conversation');
    Route::post('/whatsapp/conversations/{conversation}/assistant', [\App\Http\Controllers\Api\InboxController::class, 'assistant'])->middleware('perm:messages.reply')->whereUuid('conversation');
    Route::get('/inbox/settings', [\App\Http\Controllers\Api\InboxController::class, 'settings'])->middleware('perm:messages.view|messages.own');
    Route::put('/inbox/settings', [\App\Http\Controllers\Api\InboxController::class, 'save'])->middleware('perm:messages.edit');
    Route::get('/inbox/sources', [\App\Http\Controllers\Api\InboxController::class, 'sources'])->middleware('perm:reports.view');
    Route::put('/inbox/spend', [\App\Http\Controllers\Api\InboxController::class, 'spend'])->middleware('perm:messages.edit');
    Route::get('/messaging/meta', [\App\Http\Controllers\Api\InboxController::class, 'meta']);
    Route::put('/messaging/meta', [\App\Http\Controllers\Api\InboxController::class, 'saveMeta']);
    Route::delete('/messaging/meta', [\App\Http\Controllers\Api\InboxController::class, 'removeMeta']);
    Route::post('/messaging/meta/test', [\App\Http\Controllers\Api\InboxController::class, 'testMeta'])->middleware('throttle:10,1,meta-test');
    Route::post('/whatsapp/email', [\App\Http\Controllers\Api\WhatsAppController::class, 'startEmail'])->middleware(['perm:messages.reply', 'throttle:30,1,inbox-email']);
    Route::post('/whatsapp/conversations/{conversation}/reply', [\App\Http\Controllers\Api\WhatsAppController::class, 'reply'])->middleware(['perm:messages.reply', 'throttle:60,1,inbox-reply'])->whereUuid('conversation');
    Route::post('/whatsapp/conversations/{conversation}/resolve', [\App\Http\Controllers\Api\WhatsAppController::class, 'resolve'])->middleware('perm:messages.reply')->whereUuid('conversation');
    Route::post('/whatsapp/conversations/{conversation}/file', [\App\Http\Controllers\Api\WhatsAppController::class, 'sendFile'])->middleware(['perm:messages.reply', 'throttle:30,1,inbox-file'])->whereUuid('conversation');
    Route::get('/whatsapp/messages/{message}/media', [\App\Http\Controllers\Api\WhatsAppController::class, 'media'])->middleware('perm:messages.view|messages.own')->whereUuid('message');
    Route::get('/integrations/whatsapp/signup', [\App\Http\Controllers\Api\WhatsAppSignupController::class, 'open'])->middleware('throttle:20,1,whatsapp-signup-open');
    Route::post('/integrations/whatsapp/signup', [\App\Http\Controllers\Api\WhatsAppSignupController::class, 'finish'])->middleware('throttle:10,1,whatsapp-signup');
    Route::post('/integrations/whatsapp/pin', [\App\Http\Controllers\Api\WhatsAppSignupController::class, 'pin'])->middleware('throttle:5,10,whatsapp-pin');
    Route::get('/integrations/whatsapp/state', [\App\Http\Controllers\Api\WhatsAppSignupController::class, 'state']);
    Route::get('/messaging/whatsapp/templates/starters', [\App\Http\Controllers\Api\WhatsAppSignupController::class, 'starters']);
    Route::post('/messaging/whatsapp/templates/starters', [\App\Http\Controllers\Api\WhatsAppSignupController::class, 'submitStarter'])->middleware('throttle:20,1,whatsapp-starters');
    Route::get('/messaging/whatsapp/templates', [\App\Http\Controllers\Api\WhatsAppController::class, 'templates'])->middleware('throttle:20,1');
    Route::put('/messaging/assistant', [\App\Http\Controllers\Api\AssistantController::class, 'save'])->middleware('module:ai_assistant');
    Route::delete('/messaging/assistant', [\App\Http\Controllers\Api\AssistantController::class, 'remove'])->middleware('module:ai_assistant');
    Route::post('/messaging/assistant/test', [\App\Http\Controllers\Api\AssistantController::class, 'test'])->middleware(['module:ai_assistant', 'throttle:10,1']);

    Route::post('/messaging/whatsapp/templates', [\App\Http\Controllers\Api\WhatsAppController::class, 'submitTemplate'])->middleware('throttle:20,1');
    Route::get('/assistant/board', [\App\Http\Controllers\Api\AssistantDeskController::class, 'board'])->middleware(['module:ai_assistant', 'perm:messages.view']);
    Route::post('/assistant/simulate', [\App\Http\Controllers\Api\AssistantDeskController::class, 'simulate'])->middleware(['module:ai_assistant', 'throttle:30,1']);
    Route::get('/integrations/payment-webhooks', [\App\Http\Controllers\Api\GatewayWebhookController::class, 'index']);
    Route::post('/integrations/payment-webhooks/{webhook}/retry', [\App\Http\Controllers\Api\GatewayWebhookController::class, 'retry'])->whereUuid('webhook')->middleware('throttle:30,1');

    Route::get('/marketplace', [\App\Http\Controllers\Api\MarketplaceController::class, 'show']);
    Route::put('/marketplace', [\App\Http\Controllers\Api\MarketplaceController::class, 'save']);
    Route::put('/marketplace/publish', [\App\Http\Controllers\Api\MarketplaceController::class, 'publish'])->middleware('throttle:20,1');
    Route::post('/marketplace/photos', [\App\Http\Controllers\Api\MarketplaceController::class, 'uploadPhoto'])->middleware('throttle:60,1');
    Route::put('/marketplace/photos/order', [\App\Http\Controllers\Api\MarketplaceController::class, 'orderPhotos']);
    Route::get('/marketplace/photos/{photo}', [\App\Http\Controllers\Api\MarketplaceController::class, 'photo'])->whereUuid('photo');
    Route::delete('/marketplace/photos/{photo}', [\App\Http\Controllers\Api\MarketplaceController::class, 'removePhoto'])->whereUuid('photo');
    Route::put('/marketplace/branches/{branch}/location', [\App\Http\Controllers\Api\MarketplaceController::class, 'location'])->whereUuid('branch');
    Route::get('/marketplace/reviews', [\App\Http\Controllers\Api\MarketplaceController::class, 'reviews']);
    Route::get('/marketplace/reviews/{survey}/photo', [\App\Http\Controllers\Api\MarketplaceController::class, 'reviewPhoto'])->whereUuid('survey');
    Route::put('/marketplace/reviews/{survey}/reply', [\App\Http\Controllers\Api\MarketplaceController::class, 'reply'])->whereUuid('survey');
    Route::post('/marketplace/reviews/{survey}/report', [\App\Http\Controllers\Api\MarketplaceController::class, 'report'])->whereUuid('survey')->middleware('throttle:20,1');
    Route::get('/microsite', [\App\Http\Controllers\Api\MicrositeController::class, 'show']);
    Route::put('/microsite', [\App\Http\Controllers\Api\MicrositeController::class, 'save']);
    Route::put('/microsite/photos/{photo}', [\App\Http\Controllers\Api\MicrositeController::class, 'caption'])->whereUuid('photo');
    Route::put('/microsite/app', [\App\Http\Controllers\Api\MicrositeController::class, 'app']);
    Route::post('/microsite/app/icon', [\App\Http\Controllers\Api\MicrositeController::class, 'uploadIcon'])->middleware('throttle:30,1,microsite-icon');
    Route::delete('/microsite/app/icon', [\App\Http\Controllers\Api\MicrositeController::class, 'removeIcon']);
    Route::get('/work-photos', [\App\Http\Controllers\Api\WorkPhotoController::class, 'index']);
    Route::post('/work-photos', [\App\Http\Controllers\Api\WorkPhotoController::class, 'store'])->middleware('throttle:60,1,work-photos');
    Route::put('/work-photos/{photo}', [\App\Http\Controllers\Api\WorkPhotoController::class, 'update'])->whereUuid('photo');
    Route::delete('/work-photos/{photo}', [\App\Http\Controllers\Api\WorkPhotoController::class, 'destroy'])->whereUuid('photo');
    Route::get('/booking-page', [\App\Http\Controllers\Api\BookingPageController::class, 'show']);
    Route::put('/booking-page', [\App\Http\Controllers\Api\BookingPageController::class, 'save']);
    Route::post('/booking-page/cover', [\App\Http\Controllers\Api\BookingPageController::class, 'uploadCover']);
    Route::delete('/booking-page/cover', [\App\Http\Controllers\Api\BookingPageController::class, 'removeCover']);
    Route::put('/booking-page/publish', [\App\Http\Controllers\Api\BookingPageController::class, 'publish'])->middleware('throttle:20,1');
    Route::put('/booking-page/slug', [\App\Http\Controllers\Api\BookingPageController::class, 'slug'])->middleware('throttle:10,1');
    Route::get('/site-address', [\App\Http\Controllers\Api\SiteAddressController::class, 'show']);
    Route::put('/site-address/subdomain', [\App\Http\Controllers\Api\SiteAddressController::class, 'subdomain'])->middleware('throttle:10,1,site-subdomain');
    Route::post('/site-address/domains', [\App\Http\Controllers\Api\SiteAddressController::class, 'addDomain'])->middleware('throttle:10,1,site-domain-add');
    Route::post('/site-address/domains/{domain}/check', [\App\Http\Controllers\Api\SiteAddressController::class, 'checkDomain'])->whereUuid('domain')->middleware('throttle:20,1,site-domain-check');
    Route::put('/site-address/domains/{domain}/primary', [\App\Http\Controllers\Api\SiteAddressController::class, 'primaryDomain'])->whereUuid('domain');
    Route::delete('/site-address/domains/{domain}', [\App\Http\Controllers\Api\SiteAddressController::class, 'removeDomain'])->whereUuid('domain');
    Route::get('/link-page', [\App\Http\Controllers\Api\LinkPageController::class, 'show']);
    Route::put('/link-page', [\App\Http\Controllers\Api\LinkPageController::class, 'save']);
    Route::put('/link-page/channels', [\App\Http\Controllers\Api\LinkPageController::class, 'saveChannels']);
    Route::get('/link-page/google-feed', [\App\Http\Controllers\Api\LinkPageController::class, 'googleFeed']);
    Route::get('/branding', [BrandingController::class, 'show']);
    Route::put('/branding', [BrandingController::class, 'save']);
    Route::put('/branding/portal', [BrandingController::class, 'savePortal']);
    Route::put('/branding/privacy', [BrandingController::class, 'savePrivacy']);
    Route::put('/branding/documents', [BrandingController::class, 'saveDocuments']);
    Route::put('/branding/codes', [BrandingController::class, 'saveCodes']);
    Route::get('/branding/signature', [BrandingController::class, 'signatureFile']);
    Route::post('/branding/signature', [BrandingController::class, 'uploadSignature']);
    Route::delete('/branding/signature', [BrandingController::class, 'removeSignature']);
    Route::post('/branding/logo', [BrandingController::class, 'uploadLogo']);
    Route::delete('/branding/logo/{variant}', [BrandingController::class, 'removeLogo']);
    Route::post('/payment-links/{link}/send', [MessageController::class, 'sendPaymentLink'])->middleware('perm:sales.create');
    Route::post('/sales/{sale}/receipt/send', [MessageController::class, 'sendReceipt'])->middleware('perm:sales.view|sales.create');
    Route::put('/customers/{customer}/consents', [MessageController::class, 'consents'])->middleware('perm:customers.edit');

    Route::middleware('module:marketing')->group(function () {
        Route::get('/campaigns', [CampaignController::class, 'index'])->middleware('perm:campaigns.view');
        Route::get('/campaigns/options', [CampaignController::class, 'options'])->middleware('perm:campaigns.view');
        Route::post('/campaigns/audience', [CampaignController::class, 'audience'])->middleware('perm:campaigns.view');
        Route::get('/campaigns/segments', [CampaignController::class, 'segments'])->middleware('perm:campaigns.view');
        Route::post('/campaigns', [CampaignController::class, 'store'])->middleware(['perm:campaigns.create', 'idempotent']);
        Route::post('/campaigns/test', [CampaignController::class, 'test'])->middleware(['perm:campaigns.create', 'throttle:10,1,campaigns-test', 'idempotent']);
        Route::post('/campaigns/images', [CampaignController::class, 'uploadImage'])->middleware(['perm:campaigns.create', 'throttle:60,1,campaigns-images']);
        Route::get('/campaigns/{campaign}', [CampaignController::class, 'show'])->middleware('perm:campaigns.view');
        Route::put('/campaigns/{campaign}', [CampaignController::class, 'update'])->middleware('perm:campaigns.edit');
        Route::post('/campaigns/{campaign}/cancel', [CampaignController::class, 'cancel'])->middleware('perm:campaigns.edit');
        Route::get('/campaigns/{campaign}/recipients', [CampaignController::class, 'recipients'])->middleware('perm:campaigns.view');
        Route::post('/campaigns/{campaign}/duplicate', [CampaignController::class, 'duplicate'])->middleware(['perm:campaigns.create', 'idempotent']);
        Route::post('/campaigns/{campaign}/resend', [CampaignController::class, 'resend'])->middleware(['perm:campaigns.create', 'idempotent']);
    });

    Route::middleware('module:packages')->group(function () {
        Route::get('/packages', [PackageController::class, 'index'])->middleware('perm:packages.view');
        Route::put('/packages/rules', [PackageController::class, 'overdrawRule'])->middleware('perm:settings.edit');
        Route::get('/packages/free-times',[PackageController::class, 'freeTimes'])->middleware('perm:pos.create|agenda.create');
        Route::post('/packages/schedule/preview', [PackageController::class, 'preview'])->middleware('perm:pos.create|agenda.create');
        Route::get('/packages/{package}', [PackageController::class, 'show'])->middleware('perm:packages.view');
        Route::post('/packages/{package}/usages', [PackageController::class, 'use'])->middleware('perm:packages.use');
        Route::post('/packages/{package}/extend', [PackageController::class, 'extend'])->middleware('perm:packages.edit');
        Route::post('/packages/{package}/cancel', [PackageController::class, 'cancel'])->middleware('perm:packages.delete');
        Route::post('/packages/{package}/schedule', [PackageController::class, 'schedule'])->middleware('perm:agenda.create');
        Route::post('/package-plans', [PackageController::class, 'storePlan'])->middleware('perm:packages.create');
        Route::put('/package-plans/{plan}', [PackageController::class, 'updatePlan'])->middleware('perm:packages.edit');
        Route::delete('/package-plans/{plan}', [PackageController::class, 'destroyPlan'])->middleware('perm:packages.delete');
    });

    Route::middleware('module:memberships')->group(function () {
        Route::get('/memberships', [MembershipController::class, 'index'])->middleware('perm:memberships.view');
        Route::get('/memberships/{membership}', [MembershipController::class, 'show'])->middleware('perm:memberships.view');
        Route::post('/memberships/{membership}/pause', [MembershipController::class, 'pause'])->middleware('perm:memberships.edit');
        Route::post('/memberships/{membership}/resume', [MembershipController::class, 'resume'])->middleware('perm:memberships.edit');
        Route::post('/memberships/{membership}/cancel', [MembershipController::class, 'cancel'])->middleware('perm:memberships.delete');
        Route::post('/membership-plans', [MembershipController::class, 'storePlan'])->middleware('perm:memberships.create');
        Route::put('/membership-plans/{plan}', [MembershipController::class, 'updatePlan'])->middleware('perm:memberships.edit');
        Route::delete('/membership-plans/{plan}', [MembershipController::class, 'destroyPlan'])->middleware('perm:memberships.delete');
    });

    Route::middleware('module:packages|quotes')->group(function () {
        Route::post('/appointments/{appointment}/package', [AppointmentSaleController::class, 'usePackage'])->middleware('perm:sales.create');
        Route::delete('/appointments/{appointment}/package', [AppointmentSaleController::class, 'releasePackage'])->middleware('perm:sales.create');
    });

    Route::middleware('module:inventory')->group(function () use ($guarded) {
        $guarded('products', ProductController::class, 'products', true, ['show']);
        Route::post('/product-categories', [ProductController::class, 'storeCategory'])->middleware('perm:products.create');
        Route::get('/products/{product}', [ProductController::class, 'show'])->whereUuid('product')->middleware('perm:products.view');
        Route::post('/product-brands', [ProductController::class, 'storeBrand'])->middleware('perm:products.create');
    });

    Route::middleware('module:inventory')->group(function () {
        Route::get('/inventory', [InventoryController::class, 'index'])->middleware('perm:inventory.view');
        Route::post('/inventory/movements', [InventoryController::class, 'storeMovement'])->middleware('perm:inventory.create|inventory.edit');
        Route::get('/inventory/services/{service}/supplies', [InventoryController::class, 'serviceSupplies'])->middleware('perm:inventory.view|services.view');
        Route::put('/inventory/services/{service}/supplies', [InventoryController::class, 'updateServiceSupplies'])->middleware('perm:inventory.edit');
        Route::post('/inventory/transfers', [InventoryController::class, 'storeTransfer'])->middleware('perm:inventory.create');
        Route::post('/inventory/transfers/{transfer}/receive', [InventoryController::class, 'receiveTransfer'])->middleware('perm:inventory.create|inventory.edit');
        Route::post('/inventory/transfers/{transfer}/cancel', [InventoryController::class, 'cancelTransfer'])->middleware('perm:inventory.delete');
        Route::post('/inventory/suppliers', [InventoryController::class, 'storeSupplier'])->middleware('perm:inventory.create');
        Route::put('/inventory/suppliers/{supplier}', [InventoryController::class, 'updateSupplier'])->middleware('perm:inventory.edit');
        Route::delete('/inventory/suppliers/{supplier}', [InventoryController::class, 'destroySupplier'])->middleware('perm:inventory.delete');
        Route::post('/inventory/purchases', [InventoryController::class, 'storePurchase'])->middleware('perm:inventory.create');
        Route::post('/inventory/purchases/{order}/receive', [InventoryController::class, 'receivePurchase'])->middleware('perm:inventory.edit');
        Route::post('/inventory/purchases/{order}/cancel', [InventoryController::class, 'cancelPurchase'])->middleware('perm:inventory.delete');
    });

    Route::middleware('module:loyalty')->group(function () {
        Route::get('/loyalty', [LoyaltyController::class, 'index'])->middleware('perm:loyalty.view');
        Route::post('/loyalty/points/adjust', [LoyaltyController::class, 'adjustPoints'])->middleware('perm:loyalty.edit');
        Route::get('/loyalty/gift-cards', [LoyaltyController::class, 'giftCards'])->middleware('perm:loyalty.view');
        Route::post('/loyalty/gift-cards', [LoyaltyController::class, 'storeGiftCard'])->middleware('perm:loyalty.create');
        Route::post('/loyalty/gift-cards/{giftCard}/redeem', [LoyaltyController::class, 'redeemGiftCard'])->middleware('perm:loyalty.edit|loyalty.create');
        Route::post('/loyalty/gift-cards/{giftCard}/extend', [LoyaltyController::class, 'extendGiftCard'])->middleware('perm:loyalty.edit');
        Route::post('/loyalty/gift-cards/{giftCard}/cancel', [LoyaltyController::class, 'cancelGiftCard'])->middleware('perm:loyalty.delete');
        Route::get('/loyalty/online-gift-cards', [LoyaltyController::class, 'onlineGiftCards'])->middleware('perm:loyalty.view');
        Route::put('/loyalty/online-gift-cards', [LoyaltyController::class, 'saveOnlineGiftCards'])->middleware('perm:settings.edit');
        Route::post('/loyalty/gift-cards/{giftCard}/resend', [LoyaltyController::class, 'resendGiftCard'])->middleware(['perm:loyalty.edit', 'throttle:20,1,gift-resend'])->whereUuid('giftCard');
        Route::post('/loyalty/gift-cards/{giftCard}/block', [LoyaltyController::class, 'blockGiftCard'])->middleware('perm:loyalty.delete')->whereUuid('giftCard');
        Route::post('/loyalty/referrals', [LoyaltyController::class, 'storeReferral'])->middleware('perm:loyalty.edit');
    });

    Route::middleware('module:quotes')->group(function () {
        Route::get('/quotes', [QuoteController::class, 'index'])->middleware('perm:quotes.view');
        Route::post('/quotes', [QuoteController::class, 'store'])->middleware('perm:quotes.create');
        Route::post('/quotes/discount-approval', [PosController::class, 'approveDiscount'])->middleware(['perm:quotes.create|quotes.edit', 'throttle:6,1']);
        Route::get('/quotes/{quote}/pdf', [QuoteController::class, 'pdf'])->middleware('perm:quotes.view');
        Route::put('/quotes/{quote}', [QuoteController::class, 'update'])->middleware('perm:quotes.edit');
        Route::post('/quotes/{quote}/status', [QuoteController::class, 'changeStatus'])->middleware('perm:quotes.edit|quotes.delete');
        Route::post('/quotes/{quote}/resend', [QuoteController::class, 'resend'])->middleware(['perm:quotes.edit', 'throttle:10,1,quotes-resend']);
        Route::post('/quotes/{quote}/items/{item}/sessions', [QuoteController::class, 'recordSession'])->middleware('perm:quotes.edit');
        Route::post('/quotes/{quote}/sale', [QuoteController::class, 'createSale'])->middleware('perm:quotes.edit|sales.create');
        Route::get('/quotes/{quote}/cancel', [QuoteController::class, 'cancelPreview'])->middleware('perm:quotes.delete');
        Route::post('/quotes/{quote}/cancel', [QuoteController::class, 'cancelAccepted'])->middleware('perm:quotes.delete');
    });

    Route::middleware('module:crm')->group(function () use ($guarded) {
        Route::get('/customer-board', [CustomerBoardController::class, 'show'])->middleware('perm:customers.view|customers.create|customers.edit');
        Route::put('/customer-board/columns', [CustomerBoardController::class, 'saveColumns'])->middleware('perm:settings.edit');
        Route::put('/customers/{customer}/stage', [CustomerBoardController::class, 'move'])->middleware('perm:customers.edit');
        Route::get('/customers/{customer}/stage-changes', [CustomerBoardController::class, 'changes'])->middleware('perm:customers.view');
        Route::get('/customers/import/template', [\App\Http\Controllers\Api\CustomerImportController::class, 'template'])->middleware('perm:customers.import');
        Route::post('/customers/import/preview', [\App\Http\Controllers\Api\CustomerImportController::class, 'preview'])->middleware('perm:customers.import');
        Route::post('/customers/import', [\App\Http\Controllers\Api\CustomerImportController::class, 'store'])->middleware('perm:customers.import');
        Route::get('/customer-tags', [\App\Http\Controllers\Api\CustomerProfileController::class, 'tags'])->middleware('perm:customers.view');
        Route::post('/customer-tags', [\App\Http\Controllers\Api\CustomerProfileController::class, 'storeTag'])->middleware('perm:customers.edit');
        Route::put('/customer-tags/{tag}', [\App\Http\Controllers\Api\CustomerProfileController::class, 'updateTag'])->middleware('perm:customers.edit');
        Route::delete('/customer-tags/{tag}', [\App\Http\Controllers\Api\CustomerProfileController::class, 'destroyTag'])->middleware('perm:customers.edit');
        Route::get('/customers/{customer}/profile', [\App\Http\Controllers\Api\CustomerProfileController::class, 'show'])->middleware('perm:customers.view');
        Route::put('/customers/{customer}/tags', [\App\Http\Controllers\Api\CustomerProfileController::class, 'assignTags'])->middleware('perm:customers.edit');
        Route::get('/customers/{customer}/notes', [\App\Http\Controllers\Api\CustomerProfileController::class, 'notes'])->middleware('perm:customers.view');
        Route::post('/customers/{customer}/notes', [\App\Http\Controllers\Api\CustomerProfileController::class, 'storeNote'])->middleware('perm:customers.edit|customers.notes');
        Route::delete('/customers/{customer}/notes/{note}', [\App\Http\Controllers\Api\CustomerProfileController::class, 'destroyNote'])->middleware('perm:customers.edit|customers.notes');
        Route::get('/customers/segments', [CustomerController::class, 'segments'])->middleware('perm:customers.view');
        Route::get('/customers/heard-from', [CustomerController::class, 'heardFrom'])->middleware('perm:customers.view|customers.create|customers.edit');
        Route::get('/customers/{customer}/channels', [MessageController::class, 'channels'])->middleware('perm:messages.create')->whereUuid('customer');
        Route::post('/customers/{customer}/calls', [MessageController::class, 'logCall'])->middleware('perm:messages.create|customers.edit')->whereUuid('customer');
        $guarded('customers', CustomerController::class, 'customers', true);
        Route::put('/customers/{customer}/portal-access', [CustomerController::class, 'portalAccess'])->middleware('perm:customers.edit');
        Route::post('/customers/{customer}/merge-preview', [CustomerController::class, 'mergePreview'])->middleware('perm:customers.delete');
        Route::post('/customers/{customer}/merge', [CustomerController::class, 'merge'])->middleware('perm:customers.delete');
        Route::post('/customers/{customer}/anonymize', [CustomerController::class, 'anonymize'])->middleware('perm:customers.delete');
        Route::post('/customers/{customer}/portal-access/reset', [CustomerController::class, 'resetPortalPassword'])->middleware('perm:customers.edit');
        Route::post('/customers/{customer}/booking-strikes/forgive', [CustomerController::class, 'forgiveBooking'])->middleware('perm:customers.forgive');
        Route::apiResource('customers.dependents', CustomerDependentController::class)->only(['index'])->middleware('perm:customers.view');
        Route::apiResource('customers.dependents', CustomerDependentController::class)->only(['store', 'update', 'destroy'])->middleware('perm:customers.edit|customers.create');
    });

    Route::get('/company', [\App\Http\Controllers\Api\CompanyController::class, 'show']);
    Route::put('/company', [\App\Http\Controllers\Api\CompanyController::class, 'update'])->middleware('perm:company.edit');
    Route::get('/company/catalog-import', [\App\Http\Controllers\Api\CompanyController::class, 'catalogPreview'])->middleware('perm:company.edit');
    Route::post('/company/catalog-import', [\App\Http\Controllers\Api\CompanyController::class, 'importCatalog'])->middleware(['perm:company.edit', 'throttle:10,1']);
    Route::get('/data-migration', [\App\Http\Controllers\Api\DataMigrationController::class, 'index'])->middleware('perm:company.edit');
    Route::get('/data-migration/{kind}/template', [\App\Http\Controllers\Api\DataMigrationController::class, 'template'])->middleware('perm:company.edit')->where('kind', '[a-z]+');
    Route::post('/data-migration/{kind}/preview', [\App\Http\Controllers\Api\DataMigrationController::class, 'preview'])->middleware(['perm:company.edit', 'throttle:30,1'])->where('kind', '[a-z]+');
    Route::post('/data-migration/{kind}', [\App\Http\Controllers\Api\DataMigrationController::class, 'store'])->middleware(['perm:company.edit', 'throttle:10,1'])->where('kind', '[a-z]+');

    Route::get('/tenant-settings', [TenantSettingController::class, 'show'])->middleware('perm:settings.view');
    Route::get('/audit', [\App\Http\Controllers\Api\AuditController::class, 'tenant'])->middleware('perm:audit.view');
    Route::get('/complaints', [\App\Http\Controllers\Api\ComplaintController::class, 'index'])->middleware('perm:complaints.view');
    Route::get('/complaints/{complaint}', [\App\Http\Controllers\Api\ComplaintController::class, 'show'])->middleware('perm:complaints.view');
    Route::put('/complaints/{complaint}', [\App\Http\Controllers\Api\ComplaintController::class, 'answer'])->middleware('perm:complaints.answer');

    Route::get('/currency', [CurrencyController::class, 'show'])->middleware('perm:settings.view');
    Route::middleware('perm:settings.edit')->group(function () {
        Route::put('/currency', [CurrencyController::class, 'update']);
        Route::post('/currency/records/preview', [CurrencyController::class, 'preview']);
        Route::post('/currency/records', [CurrencyController::class, 'apply']);
        Route::post('/currency/catalog/preview', [CurrencyController::class, 'catalogPreview']);
        Route::post('/currency/catalog', [CurrencyController::class, 'catalog']);
        Route::post('/currency/changes/{change}/undo', [CurrencyController::class, 'undo'])->whereUuid('change');
        Route::post('/currency/rates', [\App\Http\Controllers\Api\ExchangeRateController::class, 'store']);
        Route::post('/currency/rates/refresh', [\App\Http\Controllers\Api\ExchangeRateController::class, 'refresh'])->middleware('throttle:10,1');
        Route::delete('/currency/rates/{rate}', [\App\Http\Controllers\Api\ExchangeRateController::class, 'destroy'])->whereUuid('rate');
        Route::put('/tenant-settings/signup', [\App\Http\Controllers\Api\CompanyAccessController::class, 'signup']);
        Route::post('/tenant-settings/code', [\App\Http\Controllers\Api\CompanyAccessController::class, 'regenerateCode'])->middleware('throttle:5,1');
    });
    Route::get('/currency/rates', [\App\Http\Controllers\Api\ExchangeRateController::class, 'index'])->middleware('perm:settings.view');
    Route::put('/tenant-settings', [TenantSettingController::class, 'update'])->middleware('perm:settings.edit');
    Route::get('/settings/rules', [\App\Http\Controllers\Api\RuleCatalogController::class, 'index'])->middleware('perm:settings.view');
    Route::put('/settings/rules/{key}', [\App\Http\Controllers\Api\RuleCatalogController::class, 'update'])->middleware('perm:settings.edit')->where('key', '[a-z_]+\.[a-z_]+');
    Route::post('/settings/rules/{key}/reset', [\App\Http\Controllers\Api\RuleCatalogController::class, 'reset'])->middleware('perm:settings.edit')->where('key', '[a-z_]+\.[a-z_]+');

    Route::middleware('module:api')->prefix('integrations/api')->group(function () {
        Route::middleware('perm:integrations.view')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'show']);
            Route::get('/webhooks/{webhook}/deliveries', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'deliveries'])->whereUuid('webhook');
            Route::get('/calendars', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'feeds']);
        });

        Route::middleware('perm:integrations.edit')->group(function () {
            Route::post('/keys', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'storeKey']);
            Route::post('/keys/{key}/revoke', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'revokeKey'])->whereUuid('key');
            Route::post('/webhooks', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'storeWebhook']);
            Route::put('/webhooks/{webhook}', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'updateWebhook'])->whereUuid('webhook');
            Route::delete('/webhooks/{webhook}', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'destroyWebhook'])->whereUuid('webhook');
            Route::post('/webhooks/{webhook}/secret', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'rotateSecret'])->whereUuid('webhook');
            Route::post('/webhooks/{webhook}/test', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'testWebhook'])->whereUuid('webhook')->middleware('throttle:20,1');
            Route::post('/webhooks/{webhook}/deliveries/{delivery}/resend', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'resend'])->whereUuid(['webhook', 'delivery'])->middleware('throttle:30,1');
            Route::post('/calendars', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'storeFeed']);
            Route::put('/calendars/{feed}', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'updateFeed'])->whereUuid('feed');
            Route::delete('/calendars/{feed}', [\App\Http\Controllers\Api\ApiIntegrationController::class, 'destroyFeed'])->whereUuid('feed');
        });
    });

    Route::prefix('access')->group(function () {
        Route::middleware('perm:users.view')->group(function () {
            Route::get('/users', [AccessController::class, 'users']);
            Route::get('/users/{user}', [AccessController::class, 'showUser']);
            Route::get('/roles', [AccessController::class, 'roles']);
            Route::get('/roles/{role}', [AccessController::class, 'showRole']);
        });

        Route::middleware('perm:users.create')->group(function () {
            Route::post('/users', [AccessController::class, 'storeUser']);
            Route::post('/roles', [AccessController::class, 'storeRole']);
        });

        Route::middleware('perm:users.edit')->group(function () {
            Route::post('/users/move-branch', [AccessController::class, 'moveBranch']);
            Route::put('/users/{user}', [AccessController::class, 'updateUser']);
            Route::put('/users/{user}/branches', [AccessController::class, 'setUserBranches']);
            Route::post('/users/{user}/password', [AccessController::class, 'resetPassword']);
            Route::post('/users/{user}/security', [AccessController::class, 'security']);
            Route::put('/users/{user}/permissions', [AccessController::class, 'setUserPermission']);
            Route::delete('/users/{user}/permissions', [AccessController::class, 'resetUserPermissions']);
            Route::put('/roles/{role}', [AccessController::class, 'updateRole']);
            Route::put('/roles/{role}/permissions', [AccessController::class, 'setRolePermission']);
            Route::post('/roles/{role}/restore', [AccessController::class, 'restoreRole']);
            Route::put('/roles/{role}/scope', [AccessController::class, 'setRoleScope']);
        });

        Route::delete('/roles/{role}', [AccessController::class, 'destroyRole'])->middleware('perm:users.delete');
    });



});