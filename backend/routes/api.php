<?php

use App\Http\Controllers\Api\AccountingCategoryController;
use App\Http\Controllers\Api\AccountingController;
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AdCampaignController;
use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\Agency\AgencyCategoryController;
use App\Http\Controllers\Api\Agency\AgencyNotificationController;
use App\Http\Controllers\Api\Agency\AgencyReportController;
use App\Http\Controllers\Api\Agency\AgencySettingsController;
use App\Http\Controllers\Api\Agency\ClientTeamController;
use App\Http\Controllers\Api\Agency\TeamMemberController;
use App\Http\Controllers\Api\Agency\PackageController;
use App\Http\Controllers\Api\Agency\PrestationActionController;
use App\Http\Controllers\Api\Agency\PrestationController;
use App\Http\Controllers\Api\Agency\PrestationOfferController;
use App\Http\Controllers\Api\Agency\PrestationReviewController;
use App\Http\Controllers\Api\AgencyController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\Auth\ChangePasswordController;
use App\Http\Controllers\Api\Auth\ClientLoginController;
use App\Http\Controllers\Api\Auth\ClientLogoutController;
use App\Http\Controllers\Api\Auth\ClientMeController;
use App\Http\Controllers\Api\Auth\DeleteAccountController;
use App\Http\Controllers\Api\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\LogoutController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\Auth\ResetPasswordController;
use App\Http\Controllers\Api\Auth\StaffLoginController;
use App\Http\Controllers\Api\Auth\TwoFactorController;
use App\Http\Controllers\Api\BilanController;
use App\Http\Controllers\Api\CashClosingController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\Api\SessionAdmissionController;
use App\Http\Controllers\Api\SessionFeedbackController;
use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\Api\Client\CartController;
use App\Http\Controllers\Api\Client\ClientAttendanceController;
use App\Http\Controllers\Api\Client\ClientCheckoutController;
use App\Http\Controllers\Api\Client\ClientEnrollmentController;
use App\Http\Controllers\Api\Client\ClientExamController;
use App\Http\Controllers\Api\Client\ClientInvoiceController;
use App\Http\Controllers\Api\Client\ClientLearnerController;
use App\Http\Controllers\Api\Client\ClientLearnerObservationController;
use App\Http\Controllers\Api\Client\ClientOfferSubscriptionController;
use App\Http\Controllers\Api\Client\ClientOrderController;
use App\Http\Controllers\Api\Client\ClientPackageSubscriptionController;
use App\Http\Controllers\Api\Client\ClientPrestationController;
use App\Http\Controllers\Api\Client\ClientSessionValidationController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\CommercialController;
use App\Http\Controllers\Api\CommercialReportController;
use App\Http\Controllers\Api\CommissionController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\ContractController;
use App\Http\Controllers\Api\CountryController;
use App\Http\Controllers\Api\CourseCategoryController;
use App\Http\Controllers\Api\CourseController;
use App\Http\Controllers\Api\CourseModuleController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExamController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\IncomeController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\FormationEnrollmentController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\LearnerController;
use App\Http\Controllers\Api\LearnerObservationController;
use App\Http\Controllers\Api\MetricsController;
use App\Http\Controllers\Api\OpportunityController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentProofController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Api\ProspectController;
use App\Http\Controllers\Api\Public\PublicCatalogController;
use App\Http\Controllers\Api\Public\PublicCertificateController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SalesTrackingController;
use App\Http\Controllers\Api\ScopeController;
use App\Http\Controllers\Api\SellerProfileController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\SecurityCenterController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\StatsController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\SubscriptionNotificationController;
use App\Http\Controllers\Api\TrainerController;
use App\Http\Controllers\Api\TrainerRealizationController;
use App\Http\Controllers\Api\TrainingSessionController;
use App\Http\Controllers\Api\TreasuryController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\UserAssignmentController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserRoleController;
use Illuminate\Support\Facades\Route;

// === Public storefront (aucune authentification) ===
Route::prefix('public')->group(function () {
    Route::get('/countries', [PublicCatalogController::class, 'countries'])->middleware('cache.response:reference,3600');
    Route::get('/agencies', [PublicCatalogController::class, 'agencies'])->middleware('cache.response:reference,3600');
    Route::get('/services', [PublicCatalogController::class, 'services'])->middleware('cache.response:data,600');
    Route::get('/services/{service}', [PublicCatalogController::class, 'service'])->middleware('cache.response:data,600');
    Route::get('/products', [PublicCatalogController::class, 'products'])->middleware('cache.response:data,600');
    Route::get('/products/{product}', [PublicCatalogController::class, 'product'])->middleware('cache.response:data,600');
    Route::get('/courses', [PublicCatalogController::class, 'courses'])->middleware('cache.response:data,600');
    Route::get('/courses/{course}', [PublicCatalogController::class, 'course'])->middleware('cache.response:data,600');
    Route::get('/packages', [PublicCatalogController::class, 'packages'])->middleware('cache.response:data,600');
    Route::get('/packages/{package}', [PublicCatalogController::class, 'package'])->middleware('cache.response:data,600');
    Route::get('/offers', [PublicCatalogController::class, 'offers'])->middleware('cache.response:data,600');
    Route::get('/agencies/{agency}/payment-methods', [PublicCatalogController::class, 'agencyPaymentMethods'])->middleware('cache.response:reference,3600');
    Route::get('/certificates/search', [PublicCertificateController::class, 'search'])->middleware('throttle:30,1');
    Route::get('/certificates/{serial}/verify', [PublicCertificateController::class, 'verify'])->middleware('throttle:60,1');
});

Route::post('/auth/login', LoginController::class);
Route::post('/auth/register', RegisterController::class);
Route::post('/auth/forgot-password', ForgotPasswordController::class)->middleware('throttle:5,1');
Route::post('/auth/reset-password', ResetPasswordController::class);
Route::post('/auth/2fa/login', [TwoFactorController::class, 'login']);
    Route::post('/auth/2fa/email/resend', [TwoFactorController::class, 'resendEmailCode'])->middleware('throttle:3,1');

Route::middleware(['auth:sanctum'])->group(function () {
    Route::put('/auth/change-password', ChangePasswordController::class);
});

// Fichiers de preuve de paiement servis par l'API, via une URL signée temporaire.
// Une URL signée évite d'exposer /storage (lien symbolique + disque) et reste
// utilisable directement dans un <img src>, qui ne peut pas porter d'en-tête
// Authorization. Hors du groupe `auth:sanctum` : c'est la signature qui autorise.
Route::get('/payment-proofs/{proof}/file', [PaymentProofController::class, 'file'])
    ->middleware('signed')
    ->name('payment-proofs.file');

Route::post('/staff/login', StaffLoginController::class)->middleware('throttle:5,1');
Route::post('/client/login', ClientLoginController::class)->middleware('throttle:5,1');
Route::post('/client/register', RegisterController::class)->middleware('throttle:3,10');

Route::middleware(['auth:sanctum', 'portal:client'])->group(function () {
    Route::post('/client/logout', ClientLogoutController::class);
    Route::get('/client/me', ClientMeController::class);
    Route::put('/client/me', [ClientMeController::class, 'update']);

    Route::get('/client/orders', [ClientOrderController::class, 'index']);
    Route::post('/client/orders', [ClientOrderController::class, 'store']);
    Route::get('/client/orders/{order}', [ClientOrderController::class, 'show']);
    Route::get('/client/cart', [CartController::class, 'index']);
    Route::put('/client/cart', [CartController::class, 'update']);
    Route::post('/client/cart/items', [CartController::class, 'addItem']);
    Route::put('/client/cart/items/{item}', [CartController::class, 'updateItem']);
    Route::delete('/client/cart/items/{item}', [CartController::class, 'removeItem']);
    Route::delete('/client/cart', [CartController::class, 'clear']);
    Route::post('/client/checkout', ClientCheckoutController::class);
    Route::get('/client/invoices', [ClientInvoiceController::class, 'index']);
    Route::get('/client/invoices/{invoice}', [ClientInvoiceController::class, 'show']);
    Route::post('/client/invoices/{invoice}/payment-proof', [ClientInvoiceController::class, 'uploadProof']);
        Route::get('/client/invoices/{invoice}/receipt', [ClientInvoiceController::class, 'receipt']);
        Route::delete('/client/invoices/{invoice}', [ClientInvoiceController::class, 'destroy']);
        Route::post('/client/packages/{package}/subscribe', ClientPackageSubscriptionController::class);
        Route::post('/client/offers/{offer}/subscribe', ClientOfferSubscriptionController::class);
    Route::get('/client/enrollments', [ClientEnrollmentController::class, 'index']);
    Route::post('/client/enrollments', [ClientEnrollmentController::class, 'store']);
    Route::get('/client/learner-profile', [ClientLearnerController::class, 'show']);
    Route::get('/client/attendances', [ClientAttendanceController::class, 'index']);
    // === Agency — Mes prestations + notation 5★ par action (D5/D11/D12) + notifications (D18) ===
    Route::get('/client/prestations', [ClientPrestationController::class, 'index']);
    Route::get('/client/prestations/{prestation}', [ClientPrestationController::class, 'show']);
    Route::get('/client/prestations/{prestation}/actions', [ClientPrestationController::class, 'actions']);
    Route::put('/client/prestations/{prestation}/review', [ClientPrestationController::class, 'reviewPrestation']);
    Route::put('/client/prestation-actions/{action}/review', [ClientPrestationController::class, 'review']);
    Route::get('/client/notifications', [AgencyNotificationController::class, 'index']);
    Route::post('/client/notifications/read-all', [AgencyNotificationController::class, 'markAllRead']);
    Route::post('/client/notifications/{notification}/read', [AgencyNotificationController::class, 'markRead']);
    Route::get('/client/observations', [ClientLearnerObservationController::class, 'index']);
    Route::post('/client/observations', [ClientLearnerObservationController::class, 'store']);
    Route::get('/client/session-validations', [ClientSessionValidationController::class, 'index']);
    Route::post('/client/session-validations', [ClientSessionValidationController::class, 'store']);
    Route::get('/client/exams', [ClientExamController::class, 'index']);
    Route::post('/client/exams/{exam}/attempts', [ClientExamController::class, 'startAttempt']);
    Route::get('/client/exam-attempts/{attempt}', [ClientExamController::class, 'showAttempt']);
    Route::post('/client/exam-attempts/{attempt}/answer', [ClientExamController::class, 'answer']);
    Route::post('/client/exam-attempts/{attempt}/submit', [ClientExamController::class, 'submit']);
    Route::get('/client/exam-attempts/{attempt}/correction', [ClientExamController::class, 'correction']);

    // 2FA par email du portail client (auto-activation, renvoi, désactivation).
    // Le défi de connexion lui-même reste public : /auth/2fa/login et
    // /auth/2fa/email/resend sont partagés par les deux portails.
    Route::post('/client/2fa/enable', [TwoFactorController::class, 'enable']);
    Route::post('/client/2fa/verify', [TwoFactorController::class, 'verify']);
    Route::post('/client/2fa/disable', [TwoFactorController::class, 'disable']);
    Route::post('/client/2fa/email/send', [TwoFactorController::class, 'sendEmailCodeToAuthenticated']);
});

// P3 (02/12) + Lot 9 (P6) : changement de mot de passe initial + 2FA obligatoire pour les rôles sensibles.
Route::middleware(['auth:sanctum', 'single.session', 'inactivity.logout', 'update.activity', 'portal:staff', 'audit.writes', 'password.changed', 'two_factor.enrolled'])->group(function () {
    Route::post('/auth/logout', LogoutController::class);
    Route::delete('/auth/account', DeleteAccountController::class);
    Route::get('/user', ProfileController::class);

    Route::post('/auth/2fa/enable', [TwoFactorController::class, 'enable']);
    Route::post('/auth/2fa/verify', [TwoFactorController::class, 'verify']);
    Route::post('/auth/2fa/disable', [TwoFactorController::class, 'disable']);
    Route::post('/auth/2fa/email/send', [TwoFactorController::class, 'sendEmailCodeToAuthenticated']);

    Route::get('/agencies/trash', [AgencyController::class, 'trash']);
    Route::post('/agencies/{agency}/restore', [AgencyController::class, 'restore']);
    Route::delete('/agencies/{agency}/force-delete', [AgencyController::class, 'forceDelete']);
    Route::apiResource('agencies', AgencyController::class);

    Route::get('/countries', [CountryController::class, 'index'])->middleware('permission:countries.consulter')->middleware('cache.response:data,300');
    Route::post('/countries', [CountryController::class, 'store'])->middleware('permission:countries.creer');
    Route::get('/countries/{country}', [CountryController::class, 'show'])->middleware('permission:countries.consulter');
    Route::put('/countries/{country}', [CountryController::class, 'update'])->middleware('permission:countries.modifier');
    // Identité du pays sur les certificats (onglet Signature & cachet de l'espace pays, 08/12).
    Route::get('/countries/{country}/document-identity', [CountryController::class, 'documentIdentity'])->middleware('permission:settings.modifier');
    Route::put('/countries/{country}/document-identity', [CountryController::class, 'updateDocumentIdentity'])->middleware('permission:settings.modifier');
    Route::delete('/countries/{country}', [CountryController::class, 'destroy'])->middleware('permission:countries.supprimer');

    Route::get('/cities', [CityController::class, 'index'])->middleware('permission:cities.consulter')->middleware('cache.response:reference,3600');
    Route::post('/cities', [CityController::class, 'store'])->middleware('permission:cities.creer');
    Route::get('/cities/{city}', [CityController::class, 'show'])->middleware('permission:cities.consulter');
    Route::put('/cities/{city}', [CityController::class, 'update'])->middleware('permission:cities.modifier');
    Route::delete('/cities/{city}', [CityController::class, 'destroy'])->middleware('permission:cities.supprimer');

    Route::get('/scope/context', [ScopeController::class, '__invoke']);
    Route::get('/scope/agencies', [ScopeController::class, 'agencies']);

    Route::get('/categories/trash', [CategoryController::class, 'trash']);
    Route::post('/categories/{category}/restore', [CategoryController::class, 'restore']);
    Route::delete('/categories/{category}/force-delete', [CategoryController::class, 'forceDelete']);
    Route::apiResource('categories', CategoryController::class)->middleware('cache.response:reference,3600');

    Route::apiResource('course-categories', CourseCategoryController::class)->middleware('cache.response:reference,3600');

    Route::post('/products', [ProductController::class, 'store'])->middleware('permission:products.creer');
    Route::get('/products/trash', [ProductController::class, 'trash'])->middleware('permission:products.consulter');
    Route::get('/products/search', [ProductController::class, 'search'])->middleware('permission:products.consulter');
    Route::get('/products/{product}', [ProductController::class, 'show'])->middleware('permission:products.consulter');
    Route::put('/products/{product}', [ProductController::class, 'update'])->middleware('permission:products.modifier');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->middleware('permission:products.supprimer');
    Route::post('/products/{product}/restore', [ProductController::class, 'restore'])->middleware('permission:products.modifier');
    Route::delete('/products/{product}/force-delete', [ProductController::class, 'forceDelete'])->middleware('permission:products.supprimer');
    Route::get('/products', [ProductController::class, 'index'])->middleware('permission:products.consulter');

    Route::post('/courses', [CourseController::class, 'store'])->middleware('permission:courses.creer');
    Route::get('/courses/trash', [CourseController::class, 'trash'])->middleware('permission:courses.consulter');
    Route::get('/courses/{course}/deployments', [CourseController::class, 'deployments'])->middleware('permission:courses.consulter');
    Route::get('/courses/{course}', [CourseController::class, 'show'])->middleware('permission:courses.consulter');
    Route::put('/courses/{course}', [CourseController::class, 'update'])->middleware('permission:courses.modifier');
    Route::delete('/courses/{course}', [CourseController::class, 'destroy'])->middleware('permission:courses.supprimer');
    Route::post('/courses/{course}/restore', [CourseController::class, 'restore'])->middleware('permission:courses.modifier');
    Route::delete('/courses/{course}/force-delete', [CourseController::class, 'forceDelete'])->middleware('permission:courses.supprimer');
    Route::get('/courses', [CourseController::class, 'index'])->middleware('permission:courses.consulter');

    Route::post('/training-sessions', [TrainingSessionController::class, 'store'])->middleware('permission:sessions.creer');
    Route::get('/training-sessions/trash', [TrainingSessionController::class, 'trash'])->middleware('permission:sessions.consulter');
    Route::get('/reports/training', [TrainingSessionController::class, 'report'])->middleware('permission:sessions.consulter')->middleware('cache.response:data,300');
    Route::post('/trainers', [TrainerController::class, 'store'])->middleware('permission:sessions.creer');
    Route::get('/trainers/available-users', [TrainerController::class, 'availableUsers'])->middleware('permission:sessions.consulter');
    // Avant /trainers/{trainer} : « candidates » n'est pas un identifiant.
    Route::get('/trainers/candidates', [TrainerController::class, 'candidates'])->middleware('permission:sessions.consulter');
    Route::post('/trainers/{trainer}/link-user', [TrainerController::class, 'linkUser'])->middleware('permission:sessions.modifier');
    Route::get('/trainers', [TrainerController::class, 'index'])->middleware('permission:sessions.consulter');
    // Avant /trainers/{trainer}/stats : sinon « me » serait résolu comme un UUID.
    // Accessible à tout compte rattaché à un profil formateur, quel que soit son rôle.
    Route::get('/trainers/me/stats', [TrainerController::class, 'meStats'])->middleware('cache.response:data,300');
    Route::get('/trainers/me/realizations', [TrainerRealizationController::class, 'index'])->middleware('trainer');
    Route::put('/trainers/me/realizations/{execution}', [TrainerRealizationController::class, 'update'])->middleware('trainer');
    Route::get('/trainers/{trainer}/stats', [TrainerController::class, 'stats'])->middleware('permission:sessions.consulter')->middleware('cache.response:data,300');
    Route::get('/trainers/{trainer}', [TrainerController::class, 'show'])->middleware('permission:sessions.consulter');
    Route::put('/trainers/{trainer}', [TrainerController::class, 'update'])->middleware('permission:sessions.modifier');
    Route::delete('/trainers/{trainer}', [TrainerController::class, 'destroy'])->middleware('permission:sessions.supprimer');
    Route::get('/learners', [LearnerController::class, 'index'])->middleware('permission:enrollments.consulter');
    // Modification d'un apprenant (prénom, nom, contact, coordonnées…). L'apprenant
    // est un compte client : droit « clients.modifier » (le commercial qui crée les
    // apprenants peut aussi corriger leurs informations).
    Route::put('/learners/{learner}', [LearnerController::class, 'update'])->middleware('permission:clients.modifier');
    Route::get('/learners/{learner}/stats', [LearnerController::class, 'stats'])->middleware('permission:enrollments.consulter')->middleware('cache.response:data,300');

    Route::get('/reports/subscriptions', [ReportController::class, 'subscriptions'])->middleware('permission:reports.consulter')->middleware('cache.response:data,300');
    Route::get('/reports/customers', [ReportController::class, 'customers'])->middleware('permission:reports.consulter')->middleware('cache.response:data,300');
    Route::get('/reports/comparison', [ReportController::class, 'comparison'])->middleware('permission:reports.consulter')->middleware('cache.response:data,300');
    Route::get('/reports/events', [ReportController::class, 'eventProfitability'])->middleware('permission:reports.consulter')->middleware('cache.response:data,300');
    Route::get('/training-sessions/{trainingSession}/module-trainers', [CourseModuleController::class, 'sessionTrainers'])->middleware('permission:sessions.consulter');
    Route::put('/training-sessions/{trainingSession}/module-trainers', [CourseModuleController::class, 'updateSessionTrainers'])->middleware('permission:sessions.modifier');
    Route::get('/training-sessions/{trainingSession}', [TrainingSessionController::class, 'show'])->middleware('permission:sessions.consulter');
    Route::put('/training-sessions/{trainingSession}', [TrainingSessionController::class, 'update'])->middleware('permission:sessions.modifier');
    Route::delete('/training-sessions/{trainingSession}', [TrainingSessionController::class, 'destroy'])->middleware('permission:sessions.supprimer');
    Route::post('/training-sessions/{trainingSession}/restore', [TrainingSessionController::class, 'restore'])->middleware('permission:sessions.modifier');
    Route::delete('/training-sessions/{trainingSession}/force-delete', [TrainingSessionController::class, 'forceDelete'])->middleware('permission:sessions.supprimer');
    Route::get('/training-sessions', [TrainingSessionController::class, 'index'])->middleware('permission:sessions.consulter');

    Route::get('/services/trash', [ServiceController::class, 'trash']);
    Route::get('/services/search', [ServiceController::class, 'search'])->middleware('permission:services.consulter');
    Route::get('/services/{service}/deployments', [ServiceController::class, 'deployments'])->middleware('permission:services.consulter');
    Route::post('/services/{service}/restore', [ServiceController::class, 'restore']);
    Route::delete('/services/{service}/force-delete', [ServiceController::class, 'forceDelete']);
    Route::apiResource('services', ServiceController::class);

    Route::post('/uploads', [UploadController::class, 'store']);

    Route::get('/clients/cities', [ClientController::class, 'cities'])->middleware('permission:clients.consulter');
    Route::get('/clients/search', [ClientController::class, 'search'])->middleware('permission:clients.consulter');
    Route::get('/clients', [ClientController::class, 'index'])->middleware('permission:clients.consulter');
    Route::post('/clients', [ClientController::class, 'store'])->middleware('permission:clients.creer');
    Route::get('/clients/{client}/history', [ClientController::class, 'history'])->middleware('permission:clients.consulter');
    Route::get('/clients/{client}', [ClientController::class, 'show'])->middleware('permission:clients.consulter');
    Route::put('/clients/{client}', [ClientController::class, 'update'])->middleware('permission:clients.modifier');
    Route::delete('/clients/{client}', [ClientController::class, 'destroy'])->middleware('permission:clients.supprimer');

    Route::get('/prospects', [ProspectController::class, 'index'])->middleware('permission:prospects.consulter');
    Route::post('/prospects', [ProspectController::class, 'store'])->middleware('permission:prospects.creer');
    Route::get('/prospects/{prospect}', [ProspectController::class, 'show'])->middleware('permission:prospects.consulter');
    Route::put('/prospects/{prospect}', [ProspectController::class, 'update'])->middleware('permission:prospects.modifier');
    Route::delete('/prospects/{prospect}', [ProspectController::class, 'destroy'])->middleware('permission:prospects.supprimer');
    Route::post('/prospects/{prospect}/convert', [ProspectController::class, 'convert'])->middleware('permission:prospects.modifier');

    Route::get('/commercials/search', [CommercialController::class, 'search'])->middleware('permission:commercials.consulter');
    Route::get('/commercials/available-users', [CommercialController::class, 'availableUsers'])->middleware('permission:commercials.consulter');
    Route::get('/commercials/ranking', [CommercialController::class, 'ranking'])->middleware('permission:commercials.consulter')->middleware('cache.response:data,300');
    Route::get('/commercials/report/options', [CommercialReportController::class, 'options'])->middleware('permission:commercials.reporting')->middleware('cache.response:data,300');
    Route::get('/commercials/report', [CommercialReportController::class, 'report'])->middleware('permission:commercials.reporting')->middleware('cache.response:data,300');
    Route::get('/commercials/report/detail', [CommercialReportController::class, 'detail'])->middleware('permission:commercials.reporting')->middleware('cache.response:data,300');
    Route::get('/sales-tracking', [SalesTrackingController::class, 'index'])->middleware('permission:commercials.reporting')->middleware('cache.response:data,300');
    Route::get('/commercials/me/stats', [CommercialController::class, 'meStats'])->middleware('cache.response:data,300');
    Route::get('/commercials/{commercial}/stats', [CommercialController::class, 'stats'])->middleware('permission:commercials.consulter')->middleware('cache.response:data,300');
    Route::post('/commercials/{commercial}/points', [CommercialController::class, 'adjustPoints'])->middleware('permission:commercials.modifier');
    Route::get('/commercials', [CommercialController::class, 'index'])->middleware('permission:commercials.consulter');
    Route::post('/commercials', [CommercialController::class, 'store'])->middleware('permission:commercials.creer');
    Route::get('/commercials/{commercial}', [CommercialController::class, 'show'])->middleware('permission:commercials.consulter');
    Route::put('/commercials/{commercial}', [CommercialController::class, 'update'])->middleware('permission:commercials.modifier');
    Route::delete('/commercials/{commercial}', [CommercialController::class, 'destroy'])->middleware('permission:commercials.supprimer');

    Route::get('/employees/search', [CommercialController::class, 'search'])->middleware('permission:employes.consulter')->defaults('intent', 'autocomplete');
    Route::get('/commercials/search', [CommercialController::class, 'search'])->middleware('permission:commercials.consulter')->defaults('intent', 'autocomplete');
    Route::get('/employees/available-users', [CommercialController::class, 'availableUsers'])->middleware('permission:employes.consulter');
    Route::get('/employees/ranking', [CommercialController::class, 'ranking'])->middleware('permission:employes.consulter')->middleware('cache.response:data,300');
    Route::get('/employees/{commercial}/stats', [CommercialController::class, 'stats'])->middleware('permission:employes.consulter')->middleware('cache.response:data,300');
    Route::post('/employees/{commercial}/points', [CommercialController::class, 'adjustPoints'])->middleware('permission:employes.modifier');
    Route::get('/employees', [CommercialController::class, 'index'])->middleware('permission:employes.consulter');
    Route::post('/employees', [CommercialController::class, 'store'])->middleware('permission:employes.creer');
    Route::get('/employees/{commercial}', [CommercialController::class, 'show'])->middleware('permission:employes.consulter');
    Route::put('/employees/{commercial}', [CommercialController::class, 'update'])->middleware('permission:employes.modifier');
    Route::delete('/employees/{commercial}', [CommercialController::class, 'destroy'])->middleware('permission:employes.supprimer');

    Route::get('/invoices', [InvoiceController::class, 'index'])->middleware('permission:invoices.consulter');
    Route::post('/invoices', [InvoiceController::class, 'store'])->middleware('permission:invoices.creer');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->middleware('permission:invoices.consulter');
    Route::put('/invoices/{invoice}', [InvoiceController::class, 'update']);
    Route::post('/invoices/{invoice}/payments', [InvoiceController::class, 'pay'])->middleware('permission:invoices.encaisser');
    Route::post('/invoices/{invoice}/validate', [InvoiceController::class, 'validateInvoice'])->middleware(['invoice.validator', 'permission:invoices.valider']);
    Route::post('/invoices/{invoice}/reject', [InvoiceController::class, 'reject'])->middleware(['invoice.validator', 'permission:invoices.valider']);
    Route::post('/invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->middleware('permission:invoices.annuler');

    Route::post('/invoices/{invoice}/payment-proof', [PaymentProofController::class, 'uploadStaffProof'])->middleware('permission:invoices.creer');
    // Règlement du reste à payer par le commercial / vendeur : la preuve part en
    // validation chez le caissier, qui l'accepte pour déclencher l'encaissement.
    Route::post('/invoices/{invoice}/pay-remaining', [PaymentProofController::class, 'payRemaining'])->middleware('permission:invoices.creer');
    Route::get('/payment-proofs', [PaymentProofController::class, 'index'])->middleware('permission:invoices.consulter');
    Route::post('/payment-proofs/{proof}/approve', [PaymentProofController::class, 'approve'])->middleware(['invoice.validator', 'permission:invoices.valider']);
    Route::post('/payment-proofs/{proof}/reject', [PaymentProofController::class, 'reject'])->middleware(['invoice.validator', 'permission:invoices.valider']);

    Route::post('/orders', [OrderController::class, 'store'])->middleware('permission:orders.creer');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->middleware('permission:orders.consulter');
    Route::put('/orders/{order}', [OrderController::class, 'update'])->middleware('permission:orders.modifier');
    Route::delete('/orders/{order}', [OrderController::class, 'destroy'])->middleware('permission:orders.supprimer');
    Route::post('/orders/{order}/confirm', [OrderController::class, 'confirm'])->middleware('permission:orders.modifier');
    Route::post('/orders/{order}/invoice', [OrderController::class, 'invoice'])->middleware('permission:orders.modifier');
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware('permission:orders.modifier');
    Route::get('/orders', [OrderController::class, 'index'])->middleware('permission:orders.consulter');

    Route::get('/promotions', [PromotionController::class, 'index'])->middleware('permission:promotions.consulter');
    Route::post('/services/{service}/promotions', [PromotionController::class, 'store'])->middleware('permission:promotions.creer');
    Route::put('/promotions/{promotion}', [PromotionController::class, 'update'])->middleware('permission:promotions.modifier');
    Route::delete('/promotions/{promotion}', [PromotionController::class, 'destroy'])->middleware('permission:promotions.supprimer');

    Route::get('/exports/agencies', [ExportController::class, 'agencies'])->middleware('permission:agencies.exporter');
    Route::get('/exports/users', [ExportController::class, 'users'])->middleware('permission:users.exporter');
    Route::get('/exports/services', [ExportController::class, 'services'])->middleware('permission:services.exporter');
    Route::get('/exports/clients', [ExportController::class, 'clients'])->middleware('permission:clients.exporter');
    Route::get('/exports/commercials', [ExportController::class, 'commercials'])->middleware('permission:commercials.exporter');
    Route::get('/exports/employees', [ExportController::class, 'employees'])->middleware('permission:employes.exporter');
    Route::get('/exports/invoices', [ExportController::class, 'invoices'])->middleware('permission:invoices.exporter');
    Route::get('/exports/activity-logs', [ExportController::class, 'activityLogs'])->middleware('permission:activity-logs.exporter');
    Route::get('/exports/accounting', [ExportController::class, 'accounting'])->middleware('permission:comptabilite.exporter');
    Route::get('/exports/bilans', [ExportController::class, 'dailyBilan'])->middleware('permission:bilans.exporter');
    Route::get('/exports/commercial-report', [ExportController::class, 'commercialReport'])->middleware('permission:commercials.reporting');

    Route::get('/accounting/transactions', [AccountingController::class, 'index'])->middleware('permission:comptabilite.consulter');

    Route::get('/accounting/catalog-revenue', [AccountingController::class, 'catalogRevenue'])->middleware('permission:comptabilite.consulter');
    Route::post('/accounting/transactions', [AccountingController::class, 'store'])->middleware('permission:comptabilite.creer');
    Route::put('/accounting/transactions/{transaction}', [AccountingController::class, 'update'])->middleware('permission:comptabilite.modifier');
    Route::delete('/accounting/transactions/{transaction}', [AccountingController::class, 'destroy'])->middleware('permission:comptabilite.supprimer');

    Route::get('/accounting/categories', [AccountingCategoryController::class, 'index'])->middleware('permission:accounting-categories.consulter');
    Route::post('/accounting/categories', [AccountingCategoryController::class, 'store'])->middleware('permission:accounting-categories.creer');
    Route::put('/accounting/categories/{category}', [AccountingCategoryController::class, 'update'])->middleware('permission:accounting-categories.modifier');
    Route::delete('/accounting/categories/{category}', [AccountingCategoryController::class, 'destroy'])->middleware('permission:accounting-categories.supprimer');

    Route::get('/activity-logs', [ActivityLogController::class, 'index'])->middleware('permission:activity-logs.consulter');

    // Centre de sécurité du super-admin (Lot 9 / P6).
    Route::get('/security/center', SecurityCenterController::class);

    Route::get('/settings', [SettingController::class, 'index'])->middleware('permission:settings.modifier');
    Route::put('/settings', [SettingController::class, 'update'])->middleware('permission:settings.modifier');

    Route::get('/stats/overview', [StatsController::class, 'overview'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/dashboard', [StatsController::class, 'overview'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/group', [StatsController::class, 'group'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/training-group', [StatsController::class, 'trainingGroup'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/country/{country}', [StatsController::class, 'country'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/dashboard', [DashboardController::class, '__invoke'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/agency/{agency}', [StatsController::class, 'agency'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/monthly-revenue', [StatsController::class, 'monthlyRevenue'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/top-commercials', [StatsController::class, 'topCommercials'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/sales-by-category', [StatsController::class, 'salesByCategory'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/payment-methods', [StatsController::class, 'paymentMethods'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/top-products', [StatsController::class, 'topProducts'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');
    Route::get('/stats/top-agencies', [StatsController::class, 'topAgencies'])->middleware('permission:stats.consulter')->middleware('cache.response:data,300');

    // Synthèse financière unique (T1.7) : 7 indicateurs + contrôle CA.
    Route::get('/metrics/summary', [MetricsController::class, 'summary'])->middleware('permission:stats.consulter');
    Route::get('/metrics/breakdown', [MetricsController::class, 'breakdown'])->middleware('permission:stats.consulter');
    Route::get('/metrics/details', [MetricsController::class, 'details'])->middleware('permission:stats.consulter');

    Route::get('/payment-methods', [TreasuryController::class, 'paymentMethods']);
    Route::post('/treasury/accounts', [TreasuryController::class, 'storeAccount'])->middleware('permission:tresories.modifier');
    Route::put('/treasury/accounts/{account}', [TreasuryController::class, 'updateAccount'])->middleware('permission:tresories.modifier');
    Route::get('/treasury/accounts', [TreasuryController::class, 'indexAccounts'])->middleware('permission:tresories.consulter');
    Route::get('/treasury/accounts/{account}', [TreasuryController::class, 'showAccount'])->middleware('permission:tresories.consulter');
    Route::get('/treasury/transactions', [TreasuryController::class, 'indexTransactions'])->middleware('permission:tresories.consulter');
    Route::post('/treasury/transfer', [TreasuryController::class, 'transfer'])->middleware('permission:tresories.modifier');

    Route::get('/treasury/closings', [CashClosingController::class, 'index'])->middleware('permission:tresories.consulter');
    Route::get('/treasury/closings/day', [CashClosingController::class, 'day'])->middleware('permission:tresories.consulter');
    Route::post('/treasury/closings', [CashClosingController::class, 'store'])->middleware('permission:tresories.modifier');
    Route::post('/treasury/closings/close-all', [CashClosingController::class, 'closeAll'])->middleware('permission:tresories.modifier');
    Route::post('/treasury/closings/reopen-all', [CashClosingController::class, 'reopenAll'])->middleware('permission:tresories.modifier');
    Route::post('/treasury/accounts/{account}/reopen', [CashClosingController::class, 'reopen'])->middleware('permission:tresories.modifier');
    // Validation des clôtures retirée (11/11) : la caissière clôture simplement.
    // Route::post('/treasury/closings/{closing}/validate', [CashClosingController::class, 'validateClosing'])->middleware('permission:tresories.modifier');

    Route::get('/bilans/period', [BilanController::class, 'period'])->middleware('permission:bilans.consulter')->middleware('cache.response:data,300');
    Route::get('/bilans', [BilanController::class, 'dailyBilan'])->middleware('permission:bilans.consulter')->middleware('cache.response:data,300');

    Route::get('/subscription-packs', [SubscriptionController::class, 'packsIndex'])->middleware('permission:abonnements.consulter');
    Route::post('/subscription-packs', [SubscriptionController::class, 'packsStore'])->middleware('permission:abonnements.creer');
    Route::put('/subscription-packs/{pack}', [SubscriptionController::class, 'packsUpdate'])->middleware('permission:abonnements.modifier');
    Route::delete('/subscription-packs/{pack}', [SubscriptionController::class, 'packsDestroy'])->middleware('permission:abonnements.supprimer');

    Route::get('/subscriptions', [SubscriptionController::class, 'index'])->middleware('permission:abonnements.consulter');
    Route::post('/subscriptions', [SubscriptionController::class, 'store'])->middleware(['subscriptions.writable', 'permission:abonnements.creer']);
    Route::get('/subscriptions/{subscription}', [SubscriptionController::class, 'show'])->middleware('permission:abonnements.consulter');
    Route::delete('/subscriptions/{subscription}', [SubscriptionController::class, 'destroy'])->middleware(['subscriptions.writable', 'permission:abonnements.supprimer']);
    Route::post('/subscriptions/{subscription}/renew', [SubscriptionController::class, 'renew'])->middleware(['subscriptions.writable', 'permission:abonnements.renouveler']);
    Route::post('/subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel'])->middleware(['subscriptions.writable', 'permission:abonnements.modifier']);

    Route::get('/subscription-notifications', [SubscriptionNotificationController::class, 'index'])->middleware('permission:abonnements.consulter');
    Route::post('/subscription-notifications/{notification}/retry', [SubscriptionNotificationController::class, 'retry'])->middleware('permission:abonnements.modifier');

    Route::put('/agencies/{agency}/chief', [UserAssignmentController::class, 'assignChief']);
    Route::delete('/agencies/{agency}/chief', [UserAssignmentController::class, 'removeChief']);
    Route::get('/agencies/{agency}/users', [UserAssignmentController::class, 'listAgencyUsers']);
    Route::post('/agencies/{agency}/users', [UserAssignmentController::class, 'assignUser']);
    Route::delete('/agencies/{agency}/users/{user}', [UserAssignmentController::class, 'removeUser']);

    Route::put('/departments/{department}/chief', [UserAssignmentController::class, 'assignDepartmentChief']);
    Route::delete('/departments/{department}/chief', [UserAssignmentController::class, 'removeDepartmentChief']);
    Route::get('/departments/trash', [DepartmentController::class, 'trash']);
    Route::post('/departments/{department}/restore', [DepartmentController::class, 'restore']);
    Route::delete('/departments/{department}/force-delete', [DepartmentController::class, 'forceDelete']);
    Route::apiResource('departments', DepartmentController::class);
    Route::get('/departments/{department}/users', [UserAssignmentController::class, 'listDepartmentUsers']);
    Route::post('/departments/{department}/users', [UserAssignmentController::class, 'assignUserToDepartment']);
    Route::delete('/departments/{department}/users/{user}', [UserAssignmentController::class, 'removeUserFromDepartment']);
    Route::get('/users/username-suggestion', [UserController::class, 'suggestUsername']);
    // P15 : liste des vendeurs (tout le staff sauf super-admin), sans filtre d'agence.
    Route::get('/users/sellers', [UserController::class, 'sellers']);
    // Fiche d'un utilisateur : ventes, factures, commissions (retour du 03/12).
    Route::get('/users/{user}/overview', [UserController::class, 'overview'])->middleware('permission:users.consulter');
    Route::apiResource('users', UserController::class)->only(['index', 'store', 'show', 'update', 'destroy']);

    Route::get('/users/{user}/role', [UserRoleController::class, 'show']);
    Route::put('/users/{user}/role', [UserRoleController::class, 'update']);
    Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword']);

    Route::get('/roles', [RoleController::class, 'index'])->middleware('cache.response:reference,3600');
    Route::post('/roles', [RoleController::class, 'store']);
    Route::put('/roles/{role}', [RoleController::class, 'update']);
    Route::delete('/roles/{role}', [RoleController::class, 'destroy']);
    Route::put('/roles/{role}/permissions', [RoleController::class, 'syncPermissions']);

    Route::get('/permissions', [PermissionController::class, 'index'])->middleware('cache.response:reference,3600');

    // === Sprint 3 : Dépenses ===
    Route::get('/expenses', [ExpenseController::class, 'index'])->middleware('permission:depenses.consulter');
    Route::post('/expenses', [ExpenseController::class, 'store'])->middleware('permission:depenses.creer');
    Route::get('/expenses/{expense}', [ExpenseController::class, 'show'])->middleware('permission:depenses.consulter');
    Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->middleware('permission:depenses.modifier');
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->middleware('permission:depenses.supprimer');
    Route::post('/expenses/{expense}/justification', [ExpenseController::class, 'uploadJustification'])->middleware('permission:depenses.consulter');
    // Créer suffit pour soumettre : la caissière n'a que depenses.creer, et le
    // circuit veut qu'elle soumette la sortie qu'elle vient de saisir (N20).
    Route::post('/expenses/{expense}/submit', [ExpenseController::class, 'submit'])->middleware('permission:depenses.creer');
    Route::post('/expenses/{expense}/approve', [ExpenseController::class, 'approve'])->middleware('permission:depenses.valider');
    Route::post('/expenses/{expense}/reject', [ExpenseController::class, 'reject'])->middleware('permission:depenses.valider');
    Route::post('/expenses/{expense}/pay', [ExpenseController::class, 'pay'])->middleware('permission:depenses.encaisser');
    Route::post('/expenses/{expense}/close', [ExpenseController::class, 'close'])->middleware('permission:depenses.modifier');
    Route::post('/expenses/{expense}/reopen', [ExpenseController::class, 'reopen'])->middleware('permission:depenses.modifier');
    Route::post('/expenses/{expense}/cancel', [ExpenseController::class, 'cancel'])->middleware('permission:depenses.supprimer');

    // === Entrées d'argent hors facture (même circuit que les sorties) ===
    Route::get('/incomes', [IncomeController::class, 'index'])->middleware('permission:entrees.consulter');
    Route::post('/incomes', [IncomeController::class, 'store'])->middleware('permission:entrees.creer');
    Route::get('/incomes/{income}', [IncomeController::class, 'show'])->middleware('permission:entrees.consulter');
    Route::put('/incomes/{income}', [IncomeController::class, 'update'])->middleware('permission:entrees.modifier');
    Route::delete('/incomes/{income}', [IncomeController::class, 'destroy'])->middleware('permission:entrees.supprimer');
    Route::post('/incomes/{income}/justification', [IncomeController::class, 'uploadJustification'])->middleware('permission:entrees.consulter');
    Route::post('/incomes/{income}/submit', [IncomeController::class, 'submit'])->middleware('permission:entrees.creer');
    Route::post('/incomes/{income}/approve', [IncomeController::class, 'approve'])->middleware('permission:entrees.valider');
    Route::post('/incomes/{income}/reject', [IncomeController::class, 'reject'])->middleware('permission:entrees.valider');
    Route::post('/incomes/{income}/receive', [IncomeController::class, 'receive'])->middleware('permission:entrees.encaisser');
    Route::post('/incomes/{income}/close', [IncomeController::class, 'close'])->middleware('permission:entrees.modifier');
    Route::post('/incomes/{income}/reopen', [IncomeController::class, 'reopen'])->middleware('permission:entrees.modifier');
    Route::post('/incomes/{income}/cancel', [IncomeController::class, 'cancel'])->middleware('permission:entrees.supprimer');

    // === T3.8-T3.11 : Publicité Pekegno (campagnes locales et nationales) ===
    Route::get('/ad-campaigns', [AdCampaignController::class, 'index'])->middleware('permission:depenses.consulter');
    Route::post('/ad-campaigns', [AdCampaignController::class, 'store'])->middleware('permission:depenses.creer');
    Route::put('/ad-campaigns/{adCampaign}', [AdCampaignController::class, 'update'])->middleware('permission:depenses.modifier');
    Route::delete('/ad-campaigns/{adCampaign}', [AdCampaignController::class, 'destroy'])->middleware('permission:depenses.supprimer');

    // === Sprint 3 : Commissions ===
    Route::get('/commission-rules', [CommissionController::class, 'indexRules'])->middleware('permission:commissions.consulter');
    Route::get('/commission-rules/{rule}/versions', [CommissionController::class, 'ruleVersions'])->middleware('permission:commissions.consulter');
    // Règles par rôle (réglages > commissions).
    Route::post('/commission-rules/compute-period', [CommissionController::class, 'computePeriod'])->middleware('permission:commissions.valider');
    Route::post('/commission-rules/{rule}/award', [CommissionController::class, 'awardManual'])->middleware('permission:commissions.valider');
    Route::put('/roles/{role}/commission-rules', [CommissionController::class, 'syncRoleRules'])->middleware('permission:commissions.modifier');
    Route::post('/commission-rules', [CommissionController::class, 'storeRule'])->middleware('permission:commissions.creer');
    Route::put('/commission-rules/{rule}', [CommissionController::class, 'updateRule'])->middleware('permission:commissions.modifier');
    Route::delete('/commission-rules/{rule}', [CommissionController::class, 'destroyRule'])->middleware('permission:commissions.supprimer');
    Route::get('/commissions/entries', [CommissionController::class, 'indexEntries'])->middleware('permission:commissions.consulter');
    Route::post('/commissions/entries', [CommissionController::class, 'storeEntry'])->middleware('permission:commissions.valider');
    Route::put('/commissions/entries/{entry}', [CommissionController::class, 'updateEntry'])->middleware('permission:commissions.valider');
    Route::post('/commissions/entries/{entry}/validate', [CommissionController::class, 'validateEntry'])->middleware('permission:commissions.valider');
    Route::post('/commissions/entries/{entry}/pay', [CommissionController::class, 'payEntry'])->middleware('permission:commissions.valider,commissions.encaisser');
    Route::post('/commissions/entries/{entry}/cancel', [CommissionController::class, 'cancelEntry'])->middleware('permission:commissions.valider');
    Route::post('/commissions/seller-profiles/{sellerProfile}/recalculate', [CommissionController::class, 'recalculateSeller'])->middleware('permission:commissions.valider');
    Route::get('/commission-payments/summary', [CommissionController::class, 'summary'])->middleware('permission:commissions.consulter')->middleware('cache.response:data,300');
    Route::post('/commission-payments', [CommissionController::class, 'storePayment'])->middleware('permission:commissions.valider,commissions.encaisser');

    // === Sprint 4 : CRM — Entreprises ===
    Route::get('/companies/search', [CompanyController::class, 'search'])->middleware('permission:entreprises.consulter');
    Route::get('/companies', [CompanyController::class, 'index'])->middleware('permission:entreprises.consulter');
    Route::post('/companies', [CompanyController::class, 'store'])->middleware('permission:entreprises.creer');
    Route::get('/companies/{company}', [CompanyController::class, 'show'])->middleware('permission:entreprises.consulter');
    Route::put('/companies/{company}', [CompanyController::class, 'update'])->middleware('permission:entreprises.modifier');
    Route::delete('/companies/{company}', [CompanyController::class, 'destroy'])->middleware('permission:entreprises.supprimer');

    // === Sprint 4 : CRM — Opportunités ===
    Route::get('/opportunities/pipeline', [OpportunityController::class, 'pipeline'])->middleware('permission:opportunites.consulter');
    Route::get('/opportunities', [OpportunityController::class, 'index'])->middleware('permission:opportunites.consulter');
    Route::post('/opportunities', [OpportunityController::class, 'store'])->middleware('permission:opportunites.creer');
    Route::get('/opportunities/{opportunity}', [OpportunityController::class, 'show'])->middleware('permission:opportunites.consulter');
    Route::put('/opportunities/{opportunity}', [OpportunityController::class, 'update'])->middleware('permission:opportunites.modifier');
    Route::post('/opportunities/{opportunity}/stage', [OpportunityController::class, 'changeStage'])->middleware('permission:opportunites.modifier');
    Route::delete('/opportunities/{opportunity}', [OpportunityController::class, 'destroy'])->middleware('permission:opportunites.supprimer');

    // === Sprint 4 : CRM — Activités ===
    Route::get('/crm/timeline', [ActivityController::class, 'timeline'])->middleware('permission:activites.consulter');
    Route::get('/activities', [ActivityController::class, 'index'])->middleware('permission:activites.consulter');
    Route::post('/activities', [ActivityController::class, 'store'])->middleware('permission:activites.creer');
    Route::get('/activities/{activity}', [ActivityController::class, 'show'])->middleware('permission:activites.consulter');
    Route::put('/activities/{activity}', [ActivityController::class, 'update'])->middleware('permission:activites.modifier');
    Route::post('/activities/{activity}/complete', [ActivityController::class, 'complete'])->middleware('permission:activites.modifier');
    Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->middleware('permission:activites.supprimer');

    // === Sprint 5 : Présences ===
    Route::get('/attendances/seances', [AttendanceController::class, 'seances'])->middleware('permission:presences.consulter');
    Route::get('/training-sessions/{session}/attendances', [AttendanceController::class, 'index'])->middleware('permission:presences.consulter');
    // presences.modifier OU formateur de la session (vérifié dans le contrôleur) :
    // un commercial / community manager lié à un profil formateur pointe ses sessions.
    Route::put('/training-sessions/{session}/attendances', [AttendanceController::class, 'bulkUpdate'])->middleware('permission:presences.consulter');

    // === Sprint 5 : Certificats ===
    Route::get('/certificates', [CertificateController::class, 'index'])->middleware('permission:certificats.consulter');
    Route::post('/certificates', [CertificateController::class, 'store'])->middleware('permission:certificats.creer');
    Route::get('/certificates/{certificate}', [CertificateController::class, 'show'])->middleware('permission:certificats.consulter');
    Route::post('/certificates/{certificate}/revoke', [CertificateController::class, 'revoke'])->middleware('permission:certificats.modifier');
    Route::get('/certificates/{certificate}/pdf', [CertificateController::class, 'pdf'])->middleware('permission:certificats.consulter');
    // Admissions d'une session (formateur de la session ou responsable, vérifié dans le contrôleur).
    Route::get('/training-sessions/{session}/admissions', [SessionAdmissionController::class, 'index'])->middleware('permission:presences.consulter');
    Route::put('/training-sessions/{session}/admissions', [SessionAdmissionController::class, 'update'])->middleware('permission:presences.consulter');
    Route::post('/training-sessions/{session}/certificates', [SessionAdmissionController::class, 'issue'])->middleware('permission:certificats.creer');
    Route::get('/training-sessions/{session}/certificates/pdf', [SessionAdmissionController::class, 'pdf'])->middleware('permission:certificats.consulter');

    // Retours de validation des sessions d'une formation (observations et notes 1–5).
    Route::get('/courses/{course}/session-feedback', [SessionFeedbackController::class, 'index'])->middleware('permission:presences.consulter');

    // Examens QCM d'une formation (académie).
    Route::get('/courses/{course}/exams', [ExamController::class, 'index'])->middleware('permission:examens.consulter');
    Route::post('/courses/{course}/exams', [ExamController::class, 'store'])->middleware('permission:examens.creer');
    Route::put('/exams/{exam}', [ExamController::class, 'update'])->middleware('permission:examens.creer');
    Route::post('/exams/{exam}/publish', [ExamController::class, 'publish'])->middleware('permission:examens.creer');
    Route::get('/exams/{exam}/results', [\App\Http\Controllers\Api\ExamResultsController::class, 'index'])->middleware('permission:examens.consulter');
    Route::get('/exam-attempts/{attempt}/review', [\App\Http\Controllers\Api\ExamResultsController::class, 'review'])->middleware('permission:examens.consulter');

    // === Sprint 5 : Contrats ===
    // === Agency — Catégories (D2) ===
    Route::get('/agency-categories', [AgencyCategoryController::class, 'index'])->middleware('permission:packages.consulter,prestations.consulter');
    Route::post('/agency-categories', [AgencyCategoryController::class, 'store'])->middleware('permission:packages.creer,prestations.creer');
    Route::put('/agency-categories/{category}', [AgencyCategoryController::class, 'update'])->middleware('permission:packages.modifier,prestations.modifier');
    Route::delete('/agency-categories/{category}', [AgencyCategoryController::class, 'destroy'])->middleware('permission:packages.supprimer,prestations.supprimer');

    // === Agency — Packages ===
    Route::get('/packages', [PackageController::class, 'index'])->middleware('permission:packages.consulter');
    Route::post('/packages', [PackageController::class, 'store'])->middleware('permission:packages.creer');
    Route::get('/packages/{package}/deployments', [PackageController::class, 'deployments'])->middleware('permission:packages.consulter');
    Route::get('/packages/{package}', [PackageController::class, 'show'])->middleware('permission:packages.consulter');
    Route::put('/packages/{package}', [PackageController::class, 'update'])->middleware('permission:packages.modifier');
    Route::delete('/packages/{package}', [PackageController::class, 'destroy'])->middleware('permission:packages.supprimer');
    Route::post('/packages/{package}/promotions', [PackageController::class, 'storePromotion'])->middleware('permission:packages.modifier');
    Route::delete('/packages/{package}/promotions/{promotion}', [PackageController::class, 'destroyPromotion'])->middleware('permission:packages.modifier');
    Route::post('/packages/{package}/subscribe', [PackageController::class, 'subscribe'])->middleware('permission:prestations.creer');

    // === Agency — Prestations ===
    // Offres de prestation (la fiche « Campagne Facebook ») : les souscriptions
    // clients restent des /prestations, filtrées par offer_id.
    Route::get('/prestation-offers', [PrestationOfferController::class, 'index'])->middleware('permission:prestations.consulter');
    Route::post('/prestation-offers', [PrestationOfferController::class, 'store'])->middleware('permission:prestations.creer');
    Route::get('/prestation-offers/{offer}/deployments', [PrestationOfferController::class, 'deployments'])->middleware('permission:prestations.consulter');
    Route::get('/prestation-offers/{offer}', [PrestationOfferController::class, 'show'])->middleware('permission:prestations.consulter');
    Route::put('/prestation-offers/{offer}', [PrestationOfferController::class, 'update'])->middleware('permission:prestations.modifier');
    Route::delete('/prestation-offers/{offer}', [PrestationOfferController::class, 'destroy'])->middleware('permission:prestations.supprimer');

    Route::get('/prestations', [PrestationController::class, 'index'])->middleware('permission:prestations.consulter');
    Route::get('/prestations/tracking', [PrestationController::class, 'tracking'])->middleware('permission:prestations.consulter');
    Route::get('/prestations/tracking/export', [PrestationController::class, 'exportTracking'])->middleware('permission:prestations.exporter');
    Route::get('/prestations/reviews/summary', [PrestationReviewController::class, 'aggregate'])->middleware('permission:prestations.consulter')->middleware('cache.response:data,300');
    Route::get('/prestation-actions/board', [PrestationActionController::class, 'board'])->middleware('permission:prestation-actions.consulter');
    Route::post('/prestations', [PrestationController::class, 'store'])->middleware('permission:prestations.creer');
    Route::get('/prestations/{prestation}', [PrestationController::class, 'show'])->middleware('permission:prestations.consulter');
    Route::put('/prestations/{prestation}', [PrestationController::class, 'update'])->middleware('permission:prestations.modifier');
    Route::delete('/prestations/{prestation}', [PrestationController::class, 'destroy'])->middleware('permission:prestations.supprimer');
    Route::post('/prestations/{prestation}/submit', [PrestationController::class, 'submit'])->middleware('permission:prestations.creer');
    Route::post('/prestations/{prestation}/validate', [PrestationController::class, 'validatePrestation'])->middleware('permission:prestations.valider');
    Route::post('/prestations/{prestation}/reject', [PrestationController::class, 'reject'])->middleware('permission:prestations.valider');
    Route::post('/prestations/{prestation}/back-to-draft', [PrestationController::class, 'backToDraft'])->middleware('permission:prestations.modifier');
    Route::post('/prestations/{prestation}/start', [PrestationController::class, 'start'])->middleware('permission:prestations.modifier');
    Route::post('/prestations/{prestation}/suspend', [PrestationController::class, 'suspend'])->middleware('permission:prestations.modifier');
    Route::post('/prestations/{prestation}/resume', [PrestationController::class, 'resume'])->middleware('permission:prestations.modifier');
    Route::post('/prestations/{prestation}/cancel', [PrestationController::class, 'cancel'])->middleware('permission:prestations.modifier');
    Route::post('/prestations/{prestation}/complete', [PrestationController::class, 'complete'])->middleware('permission:prestations.modifier');

    // === Agency — Actions des prestations (D4) ===
    Route::get('/prestations/{prestation}/actions', [PrestationActionController::class, 'index'])->middleware('permission:prestation-actions.consulter');
    Route::get('/prestations/{prestation}/actions/{action}', [PrestationActionController::class, 'show'])->middleware('permission:prestation-actions.consulter');
    Route::post('/prestations/{prestation}/actions', [PrestationActionController::class, 'store'])->middleware('permission:prestation-actions.creer');
    Route::put('/prestation-actions/{action}', [PrestationActionController::class, 'update'])->middleware('permission:prestation-actions.modifier');
    Route::delete('/prestation-actions/{action}', [PrestationActionController::class, 'destroy'])->middleware('permission:prestation-actions.supprimer');
    Route::post('/prestation-actions/{action}/status', [PrestationActionController::class, 'changeStatus'])->middleware('permission:prestation-actions.modifier');
    Route::get('/prestation-actions/{action}/comments', [PrestationActionController::class, 'comments'])->middleware('permission:prestation-actions.consulter');
    Route::post('/prestation-actions/{action}/comments', [PrestationActionController::class, 'storeComment'])->middleware('permission:prestation-actions.modifier');
    Route::get('/prestation-actions/{action}/logs', [PrestationActionController::class, 'logs'])->middleware('permission:prestation-actions.consulter');
    Route::post('/prestation-actions/{action}/logs', [PrestationActionController::class, 'storeLog'])->middleware('permission:prestation-actions.modifier');
    Route::get('/prestation-actions/{action}/executions', [PrestationActionController::class, 'executions'])->middleware('permission:prestation-actions.consulter');
    Route::post('/prestation-actions/{action}/executions', [PrestationActionController::class, 'storeExecution'])->middleware('permission:prestation-actions.modifier');
    Route::put('/prestation-action-executions/{execution}', [PrestationActionController::class, 'updateExecution'])->middleware('permission:prestation-actions.modifier');
    Route::delete('/prestation-action-executions/{execution}', [PrestationActionController::class, 'destroyExecution'])->middleware('permission:prestation-actions.modifier');

    // === Agency — Notes 5★ (lecture seule staff, D5) ===
    Route::get('/prestations/{prestation}/reviews', [PrestationReviewController::class, 'index'])->middleware('permission:prestations.consulter');
    Route::get('/prestations/{prestation}/reviews/summary', [PrestationReviewController::class, 'summary'])->middleware('permission:prestations.consulter')->middleware('cache.response:data,300');

    // === Agency — Équipe client ===
    Route::get('/client-team-roles', [ClientTeamController::class, 'roles'])->middleware('permission:equipe-client.consulter')->middleware('cache.response:reference,3600');
    Route::post('/client-team-roles', [ClientTeamController::class, 'storeRole'])->middleware('permission:equipe-client.gerer');
    Route::post('/client-team-roles/defaults', [ClientTeamController::class, 'seedDefaultRoles'])->middleware('permission:equipe-client.gerer');
    Route::put('/client-team-roles/{role}', [ClientTeamController::class, 'updateRole'])->middleware('permission:equipe-client.gerer');
    Route::delete('/client-team-roles/{role}', [ClientTeamController::class, 'destroyRole'])->middleware('permission:equipe-client.gerer');
    Route::get('/client-team', [ClientTeamController::class, 'overview'])->middleware('permission:equipe-client.consulter')->middleware('cache.response:data,300');
    Route::get('/prestations/{prestation}/team', [ClientTeamController::class, 'members'])->middleware('permission:equipe-client.consulter');
    Route::post('/prestations/{prestation}/team', [ClientTeamController::class, 'storeMember'])->middleware('permission:equipe-client.gerer');
    Route::put('/prestation-team-members/{member}', [ClientTeamController::class, 'updateMember'])->middleware('permission:equipe-client.gerer');
    Route::delete('/prestation-team-members/{member}', [ClientTeamController::class, 'destroyMember'])->middleware('permission:equipe-client.gerer');
    // Annuaire des équipiers (avec ou sans compte) + missions du connecté.
    Route::get('/team-members', [TeamMemberController::class, 'index'])->middleware('permission:equipe-client.consulter');
    Route::post('/team-members', [TeamMemberController::class, 'store'])->middleware('permission:equipe-client.gerer');
    Route::put('/team-members/{teamMember}', [TeamMemberController::class, 'update'])->middleware('permission:equipe-client.gerer');
    Route::delete('/team-members/{teamMember}', [TeamMemberController::class, 'destroy'])->middleware('permission:equipe-client.gerer');
    Route::get('/team-members/available-users', [TeamMemberController::class, 'availableUsers'])->middleware('permission:equipe-client.gerer');
    Route::post('/team-members/{teamMember}/link', [TeamMemberController::class, 'linkUser'])->middleware('permission:equipe-client.gerer');
    Route::delete('/team-members/{teamMember}/link', [TeamMemberController::class, 'unlinkUser'])->middleware('permission:equipe-client.gerer');
    Route::post('/team-members/{teamMember}/account', [TeamMemberController::class, 'createAccount'])->middleware('permission:equipe-client.gerer');
    // Suivi personnel : données strictement limitées au connecté, sans permission requise.
    Route::get('/team/missions', [ClientTeamController::class, 'missions']);

    // === Agency — Rapports, notifications, réglages ===
    Route::get('/reports/agency', AgencyReportController::class)->middleware('permission:reports.consulter,prestations.consulter')->middleware('cache.response:data,300');
    Route::get('/agency-notifications', [AgencyNotificationController::class, 'index']);
    Route::post('/agency-notifications/read-all', [AgencyNotificationController::class, 'markAllRead']);
    Route::post('/agency-notifications/{notification}/read', [AgencyNotificationController::class, 'markRead']);
    Route::get('/departments/{department}/agency-settings', [AgencySettingsController::class, 'show'])->middleware('permission:contrats.consulter');
    Route::put('/departments/{department}/agency-settings', [AgencySettingsController::class, 'update'])->middleware('permission:settings.modifier,departments.modifier');

    // === Contrats (étendus Agency) ===
    Route::post('/contracts/{contract}/suspend', [ContractController::class, 'suspend'])->middleware('permission:contrats.modifier');
    Route::post('/contracts/{contract}/resume', [ContractController::class, 'resume'])->middleware('permission:contrats.modifier');
    Route::post('/contracts/{contract}/sign', [ContractController::class, 'sign'])->middleware('permission:contrats.modifier');
    Route::get('/contracts/{contract}/pdf', [ContractController::class, 'pdf'])->middleware('permission:contrats.consulter');

    Route::get('/contracts', [ContractController::class, 'index'])->middleware('permission:contrats.consulter');
    Route::post('/contracts', [ContractController::class, 'store'])->middleware('permission:contrats.creer');
    Route::get('/contracts/{contract}', [ContractController::class, 'show'])->middleware('permission:contrats.consulter');
    Route::put('/contracts/{contract}', [ContractController::class, 'update'])->middleware('permission:contrats.modifier');
    Route::post('/contracts/{contract}/renew', [ContractController::class, 'renew'])->middleware('permission:contrats.modifier');
    Route::post('/contracts/{contract}/terminate', [ContractController::class, 'terminate'])->middleware('permission:contrats.supprimer');

    // === Academy — Modules de formation ===
    Route::get('/courses/{course}/modules', [CourseModuleController::class, 'index'])->middleware('permission:courses.consulter');
    Route::post('/courses/{course}/modules', [CourseModuleController::class, 'store'])->middleware('permission:courses.creer');
    Route::put('/courses/{course}/modules/reorder', [CourseModuleController::class, 'reorder'])->middleware('permission:courses.modifier');
    Route::get('/courses/{course}/modules/{module}', [CourseModuleController::class, 'show'])->middleware('permission:courses.consulter');
    Route::put('/courses/{course}/modules/{module}', [CourseModuleController::class, 'update'])->middleware('permission:courses.modifier');
    Route::delete('/courses/{course}/modules/{module}', [CourseModuleController::class, 'destroy'])->middleware('permission:courses.supprimer');

    // === Academy — Inscriptions formations ===
    Route::get('/formation-enrollments', [FormationEnrollmentController::class, 'index'])->middleware('permission:enrollments.consulter');
    Route::post('/formation-enrollments', [FormationEnrollmentController::class, 'store'])->middleware('permission:enrollments.creer');
    Route::get('/formation-enrollments/{formationEnrollment}', [FormationEnrollmentController::class, 'show'])->middleware('permission:enrollments.consulter');
    Route::put('/formation-enrollments/{formationEnrollment}', [FormationEnrollmentController::class, 'update'])->middleware('permission:enrollments.modifier');
    Route::delete('/formation-enrollments/{formationEnrollment}', [FormationEnrollmentController::class, 'destroy'])->middleware('permission:enrollments.supprimer');
    Route::get('/courses/{course}/learners', [FormationEnrollmentController::class, 'learners'])->middleware('permission:enrollments.consulter');

    // === Academy — Observations apprenants ===
    Route::get('/learner-observations', [LearnerObservationController::class, 'index'])->middleware('permission:presences.consulter');
    Route::post('/learner-observations', [LearnerObservationController::class, 'store'])->middleware('permission:presences.creer');
    Route::delete('/learner-observations/{learnerObservation}', [LearnerObservationController::class, 'destroy'])->middleware('permission:presences.supprimer');

    // === Academy — Promotions formations ===
    Route::post('/courses/{course}/promotions', [PromotionController::class, 'storeForFormation'])->middleware('permission:promotions.creer');

    // === Vendeurs & Commissions ===
    Route::get('/seller-profiles', [SellerProfileController::class, 'index'])->middleware('permission:commissions.consulter');
    Route::post('/seller-profiles', [SellerProfileController::class, 'store'])->middleware('permission:commissions.creer');
    Route::get('/seller-profiles/{sellerProfile}', [SellerProfileController::class, 'show'])->middleware('permission:commissions.consulter');
    Route::put('/seller-profiles/{sellerProfile}', [SellerProfileController::class, 'update'])->middleware('permission:commissions.modifier');
    Route::delete('/seller-profiles/{sellerProfile}', [SellerProfileController::class, 'destroy'])->middleware('permission:commissions.supprimer');
    Route::get('/seller-profiles/{sellerProfile}/commissions', [SellerProfileController::class, 'commissions'])->middleware('permission:commissions.consulter');
    Route::post('/seller-profiles/{sellerProfile}/pay', [SellerProfileController::class, 'payCommission'])->middleware('permission:commissions.valider,commissions.encaisser');
});
