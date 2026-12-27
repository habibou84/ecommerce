<?php

use App\Enums\Permission;
use App\Http\Controllers\Api\Partners\ConnectionController;
use App\Http\Controllers\Api\Partners\PremiumCardController;
use App\Http\Controllers\Api\Partners\ReferralTermsController;
use App\Http\Controllers\Api\V1\AccessKeyController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BagController;
use App\Http\Controllers\Api\V1\Billing\BillingController;
use App\Http\Controllers\Api\V1\Billing\CreditsController;
use App\Http\Controllers\Api\V1\Catalog\BundleController;
use App\Http\Controllers\Api\V1\Catalog\CatalogTransferController;
use App\Http\Controllers\Api\V1\Catalog\CollectionController;
use App\Http\Controllers\Api\V1\Catalog\PackController;
use App\Http\Controllers\Api\V1\Catalog\ProductController;
use App\Http\Controllers\Api\V1\Catalog\ProductImageController;
use App\Http\Controllers\Api\V1\Catalog\TagController;
use App\Http\Controllers\Api\V1\Console\ConsoleAccessKeyController;
use App\Http\Controllers\Api\V1\Console\ConsoleAuthController;
use App\Http\Controllers\Api\V1\Console\ConsoleBagController;
use App\Http\Controllers\Api\V1\Console\ConsoleController;
use App\Http\Controllers\Api\V1\Console\ConsoleCreditsController;
use App\Http\Controllers\Api\V1\Console\ConsoleFeaturesController;
use App\Http\Controllers\Api\V1\Console\ConsoleHealthController;
use App\Http\Controllers\Api\V1\Console\ConsoleHelpController;
use App\Http\Controllers\Api\V1\Console\ConsoleJibiatLinkController;
use App\Http\Controllers\Api\V1\Console\ConsoleMaterielController;
use App\Http\Controllers\Api\V1\Console\ConsolePaymentsController;
use App\Http\Controllers\Api\V1\Console\ConsolePlaceReportController;
use App\Http\Controllers\Api\V1\Console\ConsoleReferralController;
use App\Http\Controllers\Api\V1\Console\ConsoleSupportAgentController;
use App\Http\Controllers\Api\V1\Console\ConsoleTeamController;
use App\Http\Controllers\Api\V1\Console\ConsoleTodoController;
use App\Http\Controllers\Api\V1\Console\ConsoleWhatsAppController;
use App\Http\Controllers\Api\V1\Couriers\CashController;
use App\Http\Controllers\Api\V1\Couriers\CourierAppController;
use App\Http\Controllers\Api\V1\Couriers\CourierController;
use App\Http\Controllers\Api\V1\Couriers\CourierSpaceController;
use App\Http\Controllers\Api\V1\Couriers\PayrollController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\DomainController;
use App\Http\Controllers\Api\V1\Finance\CashOverviewController;
use App\Http\Controllers\Api\V1\Finance\CashRegisterController;
use App\Http\Controllers\Api\V1\Finance\RecurringExpenseController;
use App\Http\Controllers\Api\V1\HelpController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\Marketing\BoostAdsController;
use App\Http\Controllers\Api\V1\Marketing\BoostController;
use App\Http\Controllers\Api\V1\Marketing\CampaignController;
use App\Http\Controllers\Api\V1\Marketing\LiveController;
use App\Http\Controllers\Api\V1\Marketing\LiveScreenController;
use App\Http\Controllers\Api\V1\Marketing\LoyaltyController;
use App\Http\Controllers\Api\V1\Marketing\PricingController;
use App\Http\Controllers\Api\V1\Marketing\PromotionController;
use App\Http\Controllers\Api\V1\Marketing\ReviewController;
use App\Http\Controllers\Api\V1\Marketing\ShareController;
use App\Http\Controllers\Api\V1\Marketing\SocialController;
use App\Http\Controllers\Api\V1\Marketing\TrackingController;
use App\Http\Controllers\Api\V1\MaterielController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\Messaging\ConversationController;
use App\Http\Controllers\Api\V1\Messaging\ReplyBotController;
use App\Http\Controllers\Api\V1\Messaging\WhatsAppConnectSessionController;
use App\Http\Controllers\Api\V1\Messaging\WhatsAppController;
use App\Http\Controllers\Api\V1\Messaging\WhatsAppLinkController;
use App\Http\Controllers\Api\V1\Messaging\WhatsAppSalesController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\Orders\AlertSettingsController;
use App\Http\Controllers\Api\V1\Orders\CustomerController;
use App\Http\Controllers\Api\V1\Orders\DeliveryController;
use App\Http\Controllers\Api\V1\Orders\DeliveryOptionsController;
use App\Http\Controllers\Api\V1\Orders\DeliveryRatesController;
use App\Http\Controllers\Api\V1\Orders\ExpeditionController;
use App\Http\Controllers\Api\V1\Orders\MessageTextController;
use App\Http\Controllers\Api\V1\Orders\OrderController;
use App\Http\Controllers\Api\V1\Orders\OrderImportController;
use App\Http\Controllers\Api\V1\Orders\ParcelLabelController;
use App\Http\Controllers\Api\V1\Orders\ReturnController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\Payments\DepositSettingsController;
use App\Http\Controllers\Api\V1\Payments\OrderPaymentController;
use App\Http\Controllers\Api\V1\Payments\PaymentSettingsController;
use App\Http\Controllers\Api\V1\PlatformAccountController;
use App\Http\Controllers\Api\V1\PushSubscriptionController;
use App\Http\Controllers\Api\V1\Reports\StatsController;
use App\Http\Controllers\Api\V1\SetupGuideController;
use App\Http\Controllers\Api\V1\Shipping\CarrierArrivalController;
use App\Http\Controllers\Api\V1\Shipping\CarrierBalanceController;
use App\Http\Controllers\Api\V1\Shipping\CarrierController;
use App\Http\Controllers\Api\V1\Shipping\CarrierMoneyController;
use App\Http\Controllers\Api\V1\Shipping\CarrierTariffController;
use App\Http\Controllers\Api\V1\Shipping\ReturnHandoverController;
use App\Http\Controllers\Api\V1\Shipping\ShipmentController;
use App\Http\Controllers\Api\V1\Shipping\ShippingRuleController;
use App\Http\Controllers\Api\V1\SignupController;
use App\Http\Controllers\Api\V1\Stock\CountController;
use App\Http\Controllers\Api\V1\Stock\LevelController;
use App\Http\Controllers\Api\V1\Stock\LocationController;
use App\Http\Controllers\Api\V1\Stock\PurchaseOrderController;
use App\Http\Controllers\Api\V1\Stock\ReceiptController;
use App\Http\Controllers\Api\V1\Stock\StoreTransferController;
use App\Http\Controllers\Api\V1\Stock\TransferController;
use App\Http\Controllers\Api\V1\StoreController;
use App\Http\Controllers\Api\V1\StoreDataController;
use App\Http\Controllers\Api\V1\Storefront\MenuController;
use App\Http\Controllers\Api\V1\Storefront\OnlineStoreController;
use App\Http\Controllers\Api\V1\Storefront\PageController as StorePageController;
use App\Http\Controllers\Api\V1\StoreGroupController;
use App\Http\Controllers\Api\V1\SuggestionController;
use App\Http\Controllers\Api\V1\SupportSessionController;
use App\Http\Controllers\Api\V1\VerificationController;
use App\Http\Middleware\VerifyPartnerSignature;
use App\Services\Platform\JibiatLink;
use Illuminate\Support\Facades\Route;

// ── api.jibiat-marchand.com : cartes Membre Premium demandées par les entreprises de Jibiat (serveur à serveur) ──
Route::prefix('partners/v1')->name('partners.')->middleware(['zone:api', 'throttle:120,1', VerifyPartnerSignature::class])->group(function () {
    Route::post('premium-cards', [PremiumCardController::class, 'store'])->name('premium-cards.store');
    Route::get('premium-cards', [PremiumCardController::class, 'index'])->name('premium-cards.index');
    Route::delete('premium-cards/{code}', [PremiumCardController::class, 'destroy'])->where('code', '[A-Za-z0-9-]{1,20}')->name('premium-cards.destroy');
});
// Décisions des entreprises de Jibiat sur la connexion directe (contrat socle 1.12), secret de la connexion directe
Route::post('partners/v1/connections', [ConnectionController::class, 'store'])
    ->middleware(['zone:api', 'throttle:120,1', VerifyPartnerSignature::class.':connect'])->name('partners.connections.store');

// Conditions du parrainage annoncées aux entreprises de Jibiat (contrat socle 1.25) : publiques, sans clé ni signature
Route::get('partners/v1/referral-terms', ReferralTermsController::class)
    ->middleware(['zone:api', 'throttle:60,1'])->name('partners.referral-terms');

Route::prefix('v1')->name('v1.')->group(function () {
    // ── jibiat-marchand.com : création de boutique, retrouver ses boutiques ──
    Route::middleware('zone:platform')->group(function () {
        Route::get('signup/slug', [SignupController::class, 'checkSlug'])->middleware('throttle:60,1')->name('signup.slug');
        // Fenêtre Facebook ouverte depuis l'application d'une boutique : résultat déposé pour l'application
        Route::get('whatsapp/facebook/destination', [WhatsAppConnectSessionController::class, 'destination'])->middleware('throttle:60,1')->name('whatsapp.connect-session.destination');
        Route::post('whatsapp/facebook/result', [WhatsAppConnectSessionController::class, 'deliver'])->middleware('throttle:20,1')->name('whatsapp.connect-session.deliver');
        Route::get('signup/partner', [SignupController::class, 'partner'])->middleware('throttle:60,1')->name('signup.partner');
        // Un numéro qui a déjà un compte : mot de passe vérifié, donc mêmes limites que la connexion (par numéro)
        Route::post('signup', [SignupController::class, 'start'])->middleware(['throttle:verification-start', 'throttle:login'])->middleware('feature:signup')->name('signup');
        // Clé d'accès d'une carte à QR code (page jibiat-marchand.com/cle/CODE)
        Route::get('access-keys/{code}', [AccessKeyController::class, 'show'])->where('code', '[A-Za-z0-9-]{1,20}')->middleware('throttle:20,1')->name('access-keys.show');

        // Lien commun des livreurs : inscription (numéro vérifié) et connexion
        Route::post('courier-space/signup', [CourierSpaceController::class, 'signup'])->middleware(['throttle:verification-start', 'throttle:login'])->name('courier-space.signup');
        Route::post('courier-space/login', [CourierSpaceController::class, 'login'])->middleware('throttle:login')->name('courier-space.login');
        Route::post('courier-space/logout', [CourierSpaceController::class, 'logout'])->middleware('auth:sanctum')->name('courier-space.logout');

        Route::post('account/login', [PlatformAccountController::class, 'login'])->middleware('throttle:login')->name('account.login');
        Route::post('account/whatsapp', [PlatformAccountController::class, 'whatsapp'])->middleware('throttle:verification-start')->name('account.whatsapp');
        Route::middleware('auth:sanctum')->group(function () {
            Route::get('account/stores', [PlatformAccountController::class, 'stores'])->name('account.stores');
            Route::post('account/stores/{store}/open', [PlatformAccountController::class, 'open'])->whereNumber('store')->name('account.open');
            Route::post('account/logout', [PlatformAccountController::class, 'logout'])->name('account.logout');
        });
    });

    // ── Vérification d'un numéro (WhatsApp, code SMS en dernier recours) et mot de passe oublié : plateforme, boutiques, console ──
    // Écran du live (télé, tablette, ordinateur) : sans compte, relié à une boutique par un code à 4 chiffres
    Route::middleware('zone:platform,store')->group(function () {
        // Communes et quartiers du profil livreur (inscription au lien commun, Mon compte de l'application)
        Route::get('courier-space/places', [CourierSpaceController::class, 'places'])->middleware('throttle:60,1')->name('courier-space.places');
        Route::post('screens', [LiveScreenController::class, 'create'])->middleware('throttle:10,1')->name('screens.create');
        Route::get('screens/{token}', [LiveScreenController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:120,1')->middleware('cache.headers:private;no_cache;etag')->name('screens.show');
    });
    // Espace du livreur (profil, demandes des boutiques) : au lien commun et dans l'application de chaque boutique
    Route::middleware(['zone:platform,store', 'auth:sanctum'])->prefix('courier-space')->name('courier-space.')->group(function () {
        Route::get('/', [CourierSpaceController::class, 'show'])->name('show');
        Route::post('join', [CourierSpaceController::class, 'join'])->middleware('throttle:10,1')->name('join');
        Route::put('profile', [CourierSpaceController::class, 'updateProfile'])->name('profile');
        Route::post('photo', [CourierSpaceController::class, 'savePhoto'])->middleware('throttle:20,1')->name('photo.store');
        Route::get('photo', [CourierSpaceController::class, 'photo'])->name('photo');
        Route::post('id-document', [CourierSpaceController::class, 'saveIdDocument'])->middleware('throttle:10,1')->name('id-document');
        Route::post('requests/{courier}/accept', [CourierSpaceController::class, 'accept'])->whereNumber('courier')->name('requests.accept');
        Route::post('requests/{courier}/decline', [CourierSpaceController::class, 'decline'])->whereNumber('courier')->name('requests.decline');
        Route::post('stores/{courier}/leave', [CourierSpaceController::class, 'leave'])->whereNumber('courier')->name('stores.leave');
        Route::post('open', [CourierSpaceController::class, 'open'])->name('open');
    });

    Route::middleware('zone:platform,store,console')->group(function () {
        Route::post('password/forgot', [PasswordResetController::class, 'start'])->middleware('throttle:verification-start')->name('password.forgot');
        Route::get('verifications/{token}', [VerificationController::class, 'show'])->middleware('throttle:90,1')->name('verifications.show');
        Route::post('verifications/{token}/resend', [VerificationController::class, 'resend'])->middleware('throttle:verification-code')->name('verifications.resend');
        Route::post('verifications/{token}/confirm', [VerificationController::class, 'confirm'])->middleware('throttle:verification-code')->name('verifications.confirm');
    });

    // ── admin.jibiat-marchand.com : console du super administrateur ──
    Route::middleware('zone:console')->prefix('console')->name('console.')->group(function () {
        Route::post('auth/login', [ConsoleAuthController::class, 'login'])->middleware('throttle:login')->name('login');
        Route::post('auth/verify', [ConsoleAuthController::class, 'verify'])->middleware('throttle:verification-code')->name('verify');
        Route::post('auth/email', [ConsoleAuthController::class, 'verifyEmail'])->middleware('throttle:verification-code')->name('verify-email');
        Route::post('auth/totp', [ConsoleAuthController::class, 'verifyTotp'])->middleware('throttle:verification-code')->name('verify-totp');

        Route::middleware(['auth:sanctum', 'super_admin'])->group(function () {
            Route::get('auth/me', [ConsoleAuthController::class, 'me'])->name('me');
            Route::post('auth/logout', [ConsoleAuthController::class, 'logout'])->name('logout');
            // Validation en deux étapes (seules routes ouvertes tant qu'elle n'est pas activée)
            Route::get('2fa', [ConsoleAuthController::class, 'twoFactor'])->name('2fa');
            Route::post('2fa/setup', [ConsoleAuthController::class, 'twoFactorSetup'])->middleware('throttle:login')->name('2fa.setup');
            Route::post('2fa/confirm', [ConsoleAuthController::class, 'twoFactorConfirm'])->middleware('throttle:verification-code')->name('2fa.confirm');
            Route::post('2fa/recovery-codes', [ConsoleAuthController::class, 'recoveryCodes'])->middleware('throttle:login')->name('2fa.recovery');
            Route::put('account', [ConsoleAuthController::class, 'updateAccount'])->middleware('throttle:login')->name('account.update');
            Route::post('account/test-email', [ConsoleAuthController::class, 'testEmail'])->middleware('throttle:verification-start')->name('account.test-email');
            Route::get('stats', [ConsoleController::class, 'stats'])->name('stats');
            Route::get('journal', [ConsoleController::class, 'journal'])->name('journal');
            // À traiter : tout ce qui attend une action de l'équipe (et les pastilles du menu)
            Route::get('todo', [ConsoleTodoController::class, 'index'])->name('todo');
            // Fonctions de la plateforme : masquées, en test (boutiques à qui elles sont offertes) ou actives
            Route::get('features', [ConsoleFeaturesController::class, 'index'])->name('features');
            Route::put('features/{key}', [ConsoleFeaturesController::class, 'update'])->where('key', '[a-z_]+')->name('features.update');
            Route::post('features/{key}/stores', [ConsoleFeaturesController::class, 'bulk'])->where('key', '[a-z_]+')->middleware('throttle:30,1')->name('features.bulk');
            // Exceptions par boutique : une fonction offerte ou coupée, avec motif et date de fin
            Route::get('stores/{store}/features', [ConsoleFeaturesController::class, 'store'])->whereNumber('store')->name('stores.features');
            Route::put('stores/{store}/features/{key}', [ConsoleFeaturesController::class, 'decide'])->whereNumber('store')->where('key', '[a-z_]+')->name('stores.features.decide');
            // Équipe de la console, mes sessions, recherche d'utilisateurs, santé de la plateforme
            Route::get('team', [ConsoleTeamController::class, 'index'])->name('team');
            Route::post('team', [ConsoleTeamController::class, 'store'])->middleware('throttle:login')->name('team.store');
            Route::post('team/{admin}/reset-2fa', [ConsoleTeamController::class, 'resetTwoFactor'])->whereNumber('admin')->middleware('throttle:login')->name('team.reset-2fa');
            Route::post('team/{admin}/revoke', [ConsoleTeamController::class, 'revoke'])->whereNumber('admin')->middleware('throttle:login')->name('team.revoke');
            Route::get('sessions', [ConsoleTeamController::class, 'sessions'])->name('sessions');
            Route::delete('sessions/{session}', [ConsoleTeamController::class, 'closeSession'])->where('session', 'others|[a-f0-9]{64}')->name('sessions.close');
            Route::get('users', [ConsoleTeamController::class, 'users'])->middleware('throttle:60,1')->name('users');
            Route::get('health', [ConsoleHealthController::class, 'show'])->name('health');
            // Quartiers manquants signalés par les boutiques : à ajouter à la liste commune (socle)
            Route::get('place-reports', [ConsolePlaceReportController::class, 'index'])->name('place-reports');
            Route::put('place-reports/{placeReport}', [ConsolePlaceReportController::class, 'update'])->whereNumber('placeReport')->name('place-reports.update');
            Route::post('health/failed-jobs/{uuid}', [ConsoleHealthController::class, 'failedJob'])->whereUuid('uuid')->name('health.failed-job');
            Route::get('stores', [ConsoleController::class, 'stores'])->name('stores');
            Route::get('whatsapp-health', [ConsoleController::class, 'whatsappHealth'])->name('whatsapp-health');
            Route::get('stores/{store}', [ConsoleController::class, 'store'])->whereNumber('store')->name('stores.show');
            Route::post('stores/{store}/suspend', [ConsoleController::class, 'suspend'])->whereNumber('store')->name('stores.suspend');
            Route::post('stores/{store}/reactivate', [ConsoleController::class, 'reactivate'])->whereNumber('store')->name('stores.reactivate');
            Route::post('stores/{store}/trial', [ConsoleController::class, 'extendTrial'])->whereNumber('store')->name('stores.trial');
            Route::post('stores/{store}/offer', [ConsoleController::class, 'offer'])->whereNumber('store')->name('stores.offer');
            Route::post('stores/{store}/support', [ConsoleController::class, 'support'])->whereNumber('store')->name('stores.support');
            Route::post('support-sessions/{session}/end', [ConsoleController::class, 'endSupport'])->whereNumber('session')->name('support.end');
            Route::post('stores/{store}/free', [ConsoleController::class, 'storeFree'])->whereNumber('store')->name('stores.free');
            Route::get('free', [ConsoleController::class, 'free'])->name('free');
            Route::put('free', [ConsoleController::class, 'updateFree'])->name('free.update');
            Route::get('plans', [ConsoleController::class, 'plans'])->name('plans');
            // Tarifs : packs de commandes (IA incluse), illimité 30 jours, cadeaux de départ ; recharge offerte à une boutique
            Route::get('tarifs', [ConsoleCreditsController::class, 'show'])->name('tarifs');
            Route::put('tarifs', [ConsoleCreditsController::class, 'update'])->name('tarifs.update');
            // Toutes les boutiques recommencent leur essai, bonus à zéro : aperçu, puis lancement
            Route::get('trial-restart', [ConsoleCreditsController::class, 'trialPreview'])->name('trial-restart');
            Route::post('trial-restart', [ConsoleCreditsController::class, 'trialRestart'])->middleware('throttle:5,1')->name('trial-restart.run');
            Route::post('stores/{store}/credits', [ConsoleCreditsController::class, 'offer'])->whereNumber('store')->name('stores.credits');
            // Clés d'accès (cartes à QR code) : lots, cartes à imprimer, annulation
            Route::get('access-keys', [ConsoleAccessKeyController::class, 'index'])->name('access-keys');
            Route::post('access-keys', [ConsoleAccessKeyController::class, 'store'])->name('access-keys.store');
            Route::get('access-keys/{batch}', [ConsoleAccessKeyController::class, 'show'])->whereNumber('batch')->name('access-keys.show');
            Route::get('access-keys/{batch}/cards', [ConsoleAccessKeyController::class, 'cards'])->whereNumber('batch')->name('access-keys.cards');
            Route::post('access-keys/keys/{key}/revoke', [ConsoleAccessKeyController::class, 'revoke'])->whereNumber('key')->name('access-keys.revoke');
            Route::put('access-keys/premium', [ConsoleAccessKeyController::class, 'premium'])->name('access-keys.premium');
            // Matériel vendu aux e-commerçants : produits, commandes, réglages
            Route::get('materiel', [ConsoleMaterielController::class, 'index'])->name('materiel');
            Route::put('materiel/settings', [ConsoleMaterielController::class, 'settings'])->name('materiel.settings');
            Route::post('materiel/products', [ConsoleMaterielController::class, 'storeProduct'])->name('materiel.products.store');
            Route::put('materiel/products/{product}', [ConsoleMaterielController::class, 'updateProduct'])->whereNumber('product')->name('materiel.products.update');
            Route::post('materiel/products/{product}/image', [ConsoleMaterielController::class, 'image'])->whereNumber('product')->name('materiel.products.image');
            Route::post('materiel/orders/{order}/status', [ConsoleMaterielController::class, 'advance'])->whereNumber('order')->name('materiel.orders.status');
            Route::post('materiel/orders/{order}/paid', [ConsoleMaterielController::class, 'paid'])->whereNumber('order')->name('materiel.orders.paid');
            Route::get('sachets', [ConsoleBagController::class, 'index'])->name('sachets');
            Route::put('sachets/settings', [ConsoleBagController::class, 'settings'])->name('sachets.settings');
            Route::post('sachets/orders/{order}/status', [ConsoleBagController::class, 'advance'])->whereNumber('order')->name('sachets.orders.status');
            Route::post('sachets/orders/{order}/paid', [ConsoleBagController::class, 'paid'])->whereNumber('order')->name('sachets.orders.paid');
            // Centre d'aide : fiches, images, vidéo, recherches sans réponse
            Route::get('help', [ConsoleHelpController::class, 'index'])->name('help');
            Route::post('help', [ConsoleHelpController::class, 'store'])->name('help.store');
            Route::post('help/defaults', [ConsoleHelpController::class, 'defaults'])->name('help.defaults');
            Route::put('help/{article}', [ConsoleHelpController::class, 'update'])->whereNumber('article')->name('help.update');
            Route::delete('help/{article}', [ConsoleHelpController::class, 'destroy'])->whereNumber('article')->name('help.destroy');
            Route::post('help/{article}/image', [ConsoleHelpController::class, 'image'])->whereNumber('article')->name('help.image');
            Route::delete('help/{article}/images/{index}', [ConsoleHelpController::class, 'removeImage'])->whereNumber(['article', 'index'])->name('help.image.remove');
            Route::post('help/{article}/video', [ConsoleHelpController::class, 'video'])->whereNumber('article')->name('help.video');
            Route::delete('help/{article}/video', [ConsoleHelpController::class, 'removeVideo'])->whereNumber('article')->name('help.video.remove');
            Route::delete('help/misses/{miss}', [ConsoleHelpController::class, 'dismissMiss'])->whereNumber('miss')->name('help.misses.dismiss');
            // Assistant du support sur WhatsApp : activation, plafond de coût, suivi
            Route::get('support-agent', [ConsoleSupportAgentController::class, 'show'])->name('support-agent');
            Route::put('support-agent', [ConsoleSupportAgentController::class, 'update'])->name('support-agent.update');
            Route::put('plans/{plan}', [ConsoleController::class, 'updatePlan'])->whereNumber('plan')->name('plans.update');
            Route::get('invoices', [ConsoleController::class, 'invoices'])->name('invoices');
            Route::get('ai-usage', [ConsoleController::class, 'aiUsage'])->name('ai-usage');
            Route::get('payments/settings', [ConsolePaymentsController::class, 'settings'])->name('payments.settings');
            Route::put('payments/settings', [ConsolePaymentsController::class, 'update'])->name('payments.update');
            Route::put('payments/gmail/client', [ConsolePaymentsController::class, 'updateGmailClient'])->name('payments.gmail.client');
            Route::post('payments/gmail/connect', [ConsolePaymentsController::class, 'connectGmail'])->name('payments.gmail.connect');
            Route::delete('payments/gmail', [ConsolePaymentsController::class, 'disconnectGmail'])->name('payments.gmail.disconnect');
            Route::post('payments/wave-qr', [ConsolePaymentsController::class, 'uploadQr'])->name('payments.qr');
            Route::put('payments/mail', [ConsolePaymentsController::class, 'updateMail'])->name('payments.mail');
            Route::post('payments/test-alert', [ConsolePaymentsController::class, 'testAlert'])->middleware('throttle:5,1')->name('payments.test-alert');
            Route::delete('payments/wave-qr', [ConsolePaymentsController::class, 'removeQr'])->name('payments.qr.remove');
            Route::post('payments/gateway', [ConsolePaymentsController::class, 'linkGateway'])->middleware('throttle:10,1')->name('payments.gateway.link');
            Route::delete('payments/gateway', [ConsolePaymentsController::class, 'unlinkGateway'])->name('payments.gateway.unlink');
            Route::get('payments/notifications', [ConsolePaymentsController::class, 'notifications'])->name('payments.notifications');
            Route::get('payments/pending', [ConsolePaymentsController::class, 'pending'])->name('payments.pending');
            Route::post('payments/{invoice}/decide', [ConsolePaymentsController::class, 'decide'])->whereNumber('invoice')->name('payments.decide');
            // Liaison avec Jibiat (livraison) : secrets partagés et adresses, sans toucher au fichier .env
            Route::get('jibiat-link', [ConsoleJibiatLinkController::class, 'show'])->name('jibiat-link');
            Route::put('jibiat-link', [ConsoleJibiatLinkController::class, 'update'])->middleware('throttle:20,1')->name('jibiat-link.update');
            Route::delete('jibiat-link/{field}', [ConsoleJibiatLinkController::class, 'reset'])->whereIn('field', [...JibiatLink::SECRETS, ...JibiatLink::ADDRESSES])->name('jibiat-link.reset');
            Route::get('referrals', [ConsoleReferralController::class, 'index'])->name('referrals');
            Route::put('referrals/settings', [ConsoleReferralController::class, 'settings'])->name('referrals.settings');
            Route::post('referrals/{partner}/pay', [ConsoleReferralController::class, 'pay'])->where('partner', '[a-z0-9-]{1,80}')->name('referrals.pay');
            Route::get('whatsapp', [ConsoleWhatsAppController::class, 'show'])->name('whatsapp.show');
            Route::post('whatsapp/embedded', [ConsoleWhatsAppController::class, 'connect'])->middleware('throttle:login')->name('whatsapp.connect');
            Route::post('whatsapp/manual', [ConsoleWhatsAppController::class, 'manual'])->middleware('throttle:login')->name('whatsapp.manual');
            Route::get('whatsapp/onboarding', [ConsoleWhatsAppController::class, 'onboarding'])->name('whatsapp.onboarding');
            Route::put('whatsapp/onboarding', [ConsoleWhatsAppController::class, 'updateOnboarding'])->name('whatsapp.onboarding.update');
            Route::post('whatsapp/onboarding/template', [ConsoleWhatsAppController::class, 'onboardingTemplate'])->middleware('throttle:10,1')->name('whatsapp.onboarding.template');
            Route::get('whatsapp/signups', [ConsoleWhatsAppController::class, 'signups'])->name('whatsapp.signups');
            Route::put('whatsapp/signups', [ConsoleWhatsAppController::class, 'updateSignups'])->name('whatsapp.signups.update');
            Route::get('whatsapp/catchup', [ConsoleWhatsAppController::class, 'catchUp'])->name('whatsapp.catchup');
            Route::post('whatsapp/catchup/{action}', [ConsoleWhatsAppController::class, 'catchUpAction'])->whereIn('action', ['start', 'pause', 'templates'])->middleware('throttle:10,1')->name('whatsapp.catchup.action');
            Route::delete('whatsapp', [ConsoleWhatsAppController::class, 'disconnect'])->name('whatsapp.disconnect');
            Route::post('whatsapp/qr', [ConsoleWhatsAppController::class, 'qr'])->middleware('throttle:30,1')->name('whatsapp.qr');
            Route::get('whatsapp/qr', [ConsoleWhatsAppController::class, 'qrStatus'])->middleware('throttle:90,1')->name('whatsapp.qr.status');
            Route::post('whatsapp/pair', [ConsoleWhatsAppController::class, 'pair'])->middleware('throttle:10,1')->name('whatsapp.pair');
            Route::put('whatsapp/sms', [ConsoleWhatsAppController::class, 'sms'])->name('whatsapp.sms');
            Route::get('whatsapp/conversations', [ConsoleWhatsAppController::class, 'conversations'])->name('whatsapp.conversations');
            Route::get('whatsapp/conversations/{conversation}', [ConsoleWhatsAppController::class, 'messages'])->whereNumber('conversation')->name('whatsapp.messages');
            Route::post('whatsapp/conversations/{conversation}/robot', [ConsoleWhatsAppController::class, 'resumeRobot'])->whereNumber('conversation')->name('whatsapp.robot');
            Route::post('whatsapp/conversations/{conversation}/reply', [ConsoleWhatsAppController::class, 'reply'])->whereNumber('conversation')->middleware('throttle:30,1')->name('whatsapp.reply');
        });
    });

    // ── {slug}.jibiat-marchand.com : gestion de la boutique ──
    Route::middleware('zone:store')->group(function () {
        Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');
        Route::post('auth/whatsapp', [AuthController::class, 'whatsapp'])->middleware('throttle:verification-start')->name('auth.whatsapp');
        Route::get('invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
        Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])->middleware('throttle:login')->name('invitations.accept');

        Route::middleware(['auth:sanctum', 'member'])->group(function () {
            Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
            Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
            Route::post('auth/switch/{store}', [AuthController::class, 'switch'])->whereNumber('store')->name('auth.switch');
            Route::post('devices', [DeviceController::class, 'store'])->name('devices.store');
            Route::delete('devices', [DeviceController::class, 'destroy'])->name('devices.destroy');
            Route::get('push', [PushSubscriptionController::class, 'show'])->name('push.show');
            Route::post('push/subscriptions', [PushSubscriptionController::class, 'store'])->middleware('throttle:20,1')->name('push.store');
            Route::delete('push/subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push.destroy');
            Route::post('push/test', [PushSubscriptionController::class, 'test'])->middleware('throttle:5,1')->name('push.test');
            Route::put('auth/account', [AuthController::class, 'updateAccount'])->name('auth.account');
            Route::put('auth/password', [AuthController::class, 'updatePassword'])->middleware('throttle:login')->name('auth.password');
            Route::delete('auth/account', [AuthController::class, 'destroyAccount'])->middleware('throttle:login')->name('auth.account.destroy');

            Route::get('store', [StoreController::class, 'show'])->name('store.show');
            Route::middleware('permission:'.Permission::StoreManage->value)->group(function () {
                Route::get('domains', [DomainController::class, 'index'])->middleware('feature:custom_domain')->name('domains.index');
                Route::post('domains', [DomainController::class, 'store'])->middleware('throttle:10,1')->middleware('feature:custom_domain')->name('domains.store');
                Route::post('domains/{domain}/verify', [DomainController::class, 'verify'])->whereNumber('domain')->middleware('throttle:20,1')->middleware('feature:custom_domain')->name('domains.verify');
                Route::post('domains/{domain}/primary', [DomainController::class, 'primary'])->whereNumber('domain')->middleware('feature:custom_domain')->name('domains.primary');
                Route::delete('domains/{domain}', [DomainController::class, 'destroy'])->whereNumber('domain')->middleware('feature:custom_domain')->name('domains.destroy');
                Route::patch('store', [StoreController::class, 'update'])->name('store.update');
                Route::put('store/slug', [StoreController::class, 'changeSlug'])->name('store.slug');
            });

            Route::middleware('permission:'.Permission::TeamManage->value)->group(function () {
                Route::get('team/roles', [MemberController::class, 'roles'])->name('team.roles');
                Route::get('team/members', [MemberController::class, 'index'])->name('team.members');
                Route::get('team/stores', [MemberController::class, 'stores'])->name('team.stores');
                Route::put('team/members/{member}/stores', [MemberController::class, 'updateStores'])->whereNumber('member')->name('team.members.stores');
                Route::patch('team/members/{member}', [MemberController::class, 'update'])->whereNumber('member')->name('team.members.update');
                Route::delete('team/members/{member}', [MemberController::class, 'destroy'])->whereNumber('member')->name('team.members.destroy');
                Route::get('team/invitations', [InvitationController::class, 'index'])->name('team.invitations');
                Route::post('team/invitations', [InvitationController::class, 'store'])->name('team.invitations.store');
                Route::delete('team/invitations/{invitation}', [InvitationController::class, 'destroy'])->whereNumber('invitation')->name('team.invitations.destroy');
            });

            Route::get('dashboard', DashboardController::class)->name('dashboard');
            // Guide de démarrage pas à pas (étapes selon le rôle de chacun)
            Route::get('setup-guide', [SetupGuideController::class, 'show'])->name('setup-guide.show');
            Route::post('setup-guide/welcome', [SetupGuideController::class, 'finishWelcome'])->name('setup-guide.welcome');
            Route::put('setup-guide/{step}', [SetupGuideController::class, 'skip'])->where('step', '[a-z_]+')->name('setup-guide.skip');
            // Centre d'aide : fiches, recherche, avis
            Route::get('help', [HelpController::class, 'index'])->middleware('throttle:60,1')->name('help');
            Route::get('help/{slug}', [HelpController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('help.show');
            Route::post('help/{slug}/vote', [HelpController::class, 'vote'])->where('slug', '[a-z0-9-]+')->name('help.vote');
            // La boutique met fin à un accès du support de la plateforme
            Route::post('support-sessions/{session}/end', SupportSessionController::class)->whereNumber('session')
                ->middleware('permission:'.Permission::TeamManage->value)->name('support.end');

            // ── Boutiques du propriétaire ──
            Route::prefix('my-stores')->name('my-stores.')->group(function () {
                Route::get('/', [StoreGroupController::class, 'index'])->name('index');
                Route::get('stats', [StoreGroupController::class, 'stats'])->name('stats');
                Route::get('cash', [StoreGroupController::class, 'cash'])->name('cash');
                Route::get('couriers', [StoreGroupController::class, 'couriers'])->name('couriers');
                Route::post('couriers/{courier}/stores/{store}', [StoreGroupController::class, 'shareCourier'])->whereNumber(['courier', 'store'])->name('couriers.share');
                Route::delete('couriers/{courier}/stores/{store}', [StoreGroupController::class, 'unshareCourier'])->whereNumber(['courier', 'store'])->name('couriers.unshare');
                Route::post('couriers/{courier}/remittances', [StoreGroupController::class, 'remitCourier'])->whereNumber('courier')->name('couriers.remit');
                Route::post('couriers/{courier}/payouts', [StoreGroupController::class, 'payCourier'])->whereNumber('courier')->name('couriers.pay');
                Route::post('/', [StoreGroupController::class, 'store'])->middleware('throttle:10,1')->name('store');
                Route::post('{store}/attach', [StoreGroupController::class, 'attach'])->whereNumber('store')->name('attach');
                Route::delete('{store}/attach', [StoreGroupController::class, 'detach'])->whereNumber('store')->name('detach');
            });

            // ── Abonnement de la boutique ──
            Route::middleware('permission:'.Permission::BillingManage->value)->prefix('billing')->name('billing.')->group(function () {
                Route::get('/', [BillingController::class, 'show'])->name('show');
                Route::post('checkout', [BillingController::class, 'checkout'])->middleware('throttle:10,1')->name('checkout');
                Route::post('access-key', [AccessKeyController::class, 'redeem'])->middleware('throttle:10,1')->name('access-key');
                Route::post('invoices/{number}/check', [BillingController::class, 'check'])->where('number', 'JM-\\d{4}-\\d{6}')->name('check');
                Route::post('invoices/{number}/paid', [BillingController::class, 'claimPaid'])->middleware('throttle:10,1')->where('number', 'JM-\\d{4}-\\d{6}')->name('paid');
                Route::get('invoices/{invoice}/receipt', [BillingController::class, 'receipt'])->whereNumber('invoice')->name('receipt');
                Route::post('cancel', [BillingController::class, 'cancel'])->name('cancel');
            });
            // ── Solde de la boutique : commandes (live, WhatsApp, boost) et actions IA, packs ou illimité 30 jours ──
            Route::get('credits', [CreditsController::class, 'show'])->name('credits.show');
            Route::post('credits/checkout', [CreditsController::class, 'checkout'])->middleware('throttle:10,1')->name('credits.checkout');
            Route::post('credits/{number}/confirm', [CreditsController::class, 'confirm'])->where('number', 'JM-\\d{4}-\\d{6}')->middleware('throttle:30,1')->name('credits.confirm');
            Route::post('credits/{number}/paid', [CreditsController::class, 'claimPaid'])->where('number', 'JM-\\d{4}-\\d{6}')->middleware('throttle:10,1')->name('credits.paid');
            // ── Suggestions « Bon à savoir » : un service utile proposé à l'endroit où il sert ──
            Route::get('suggestions', [SuggestionController::class, 'show'])->name('suggestions.show');
            Route::post('suggestions/{key}', [SuggestionController::class, 'act'])->whereIn('key', ['recap', 'low_balance'])->middleware('throttle:60,1')->name('suggestions.act');
            // ── Matériel de la plateforme (étiquettes, imprimantes, accessoires de live) ──
            Route::get('materiel/suggest', [MaterielController::class, 'suggest'])->name('materiel.suggest');
            Route::middleware('permission:'.Permission::BillingManage->value)->prefix('materiel')->name('materiel.')->group(function () {
                Route::get('/', [MaterielController::class, 'index'])->name('index');
                Route::post('orders', [MaterielController::class, 'store'])->middleware('throttle:10,1')->name('orders.store');
                Route::post('orders/{order}/paid', [MaterielController::class, 'claim'])->whereNumber('order')->middleware('throttle:10,1')->name('orders.paid');
                Route::post('orders/{order}/cancel', [MaterielController::class, 'cancel'])->whereNumber('order')->name('orders.cancel');
            });
            // ── Sachets personnalisés (logo et nom de l'entreprise), commandés à la plateforme ──
            Route::middleware('permission:'.Permission::BillingManage->value)->prefix('sachets')->name('sachets.')->group(function () {
                Route::get('/', [BagController::class, 'index'])->name('index');
                Route::post('logo', [BagController::class, 'logo'])->middleware('throttle:20,1')->name('logo');
                Route::post('quote', [BagController::class, 'quote'])->middleware('throttle:60,1')->name('quote');
                Route::post('orders', [BagController::class, 'store'])->middleware('throttle:10,1')->name('orders.store');
                Route::post('orders/{order}/paid', [BagController::class, 'claim'])->whereNumber('order')->middleware('throttle:10,1')->name('orders.paid');
                Route::post('orders/{order}/cancel', [BagController::class, 'cancel'])->whereNumber('order')->name('orders.cancel');
            });
            Route::get('stats', [StatsController::class, 'show'])->middleware('permission:'.Permission::FinanceView->value)->name('stats');
            Route::post('stats/ask', [StatsController::class, 'ask'])->middleware(['permission:'.Permission::FinanceView->value, 'throttle:30,1'])->name('stats.ask');
            Route::get('cash-overview', [CashOverviewController::class, 'show'])->middleware('permission:'.Permission::FinanceView->value)->name('cash.overview');
            Route::get('cash-register', [CashRegisterController::class, 'show'])->middleware('permission:'.Permission::CashManage->value.'|'.Permission::FinanceView->value)->name('cash-register.show');
            Route::get('recurring-expenses', [RecurringExpenseController::class, 'index'])->middleware('permission:'.Permission::CashManage->value.'|'.Permission::FinanceView->value)->name('recurring-expenses.index');
            Route::middleware('permission:'.Permission::CashManage->value)->group(function () {
                Route::post('cash-register/open', [CashRegisterController::class, 'open'])->name('cash-register.open');
                Route::post('cash-register/close', [CashRegisterController::class, 'close'])->name('cash-register.close');
                Route::post('cash-register/movements', [CashRegisterController::class, 'movement'])->name('cash-register.movements');
                Route::post('recurring-expenses', [RecurringExpenseController::class, 'store'])->name('recurring-expenses.store');
                Route::put('recurring-expenses/{expense}', [RecurringExpenseController::class, 'update'])->whereNumber('expense')->name('recurring-expenses.update');
                Route::delete('recurring-expenses/{expense}', [RecurringExpenseController::class, 'destroy'])->whereNumber('expense')->name('recurring-expenses.destroy');
                Route::post('counter-sales', [CashRegisterController::class, 'sell'])->middleware('throttle:60,1')->name('counter-sales.store');
                Route::post('counter-sales/{order}/whatsapp', [CashRegisterController::class, 'receiptWhatsapp'])->whereNumber('order')->name('counter-sales.whatsapp');
            });
            Route::get('reports/schedule', [StatsController::class, 'schedule'])->middleware('permission:'.Permission::OrdersView->value)->name('reports.schedule');
            Route::put('reports/schedule', [StatsController::class, 'updateSchedule'])->middleware('permission:'.Permission::OrdersView->value)->name('reports.schedule.update');
            // ── Données de la boutique : export complet et fermeture (propriétaire, contrôle dans le contrôleur) ──
            Route::get('store-data/exports', [StoreDataController::class, 'index'])->name('store-data.exports');
            Route::post('store-data/exports', [StoreDataController::class, 'export'])->middleware('throttle:5,1')->name('store-data.export');
            Route::get('store-data/exports/{export}/download', [StoreDataController::class, 'download'])->whereNumber('export')->name('store-data.download');
            Route::post('store-data/close', [StoreDataController::class, 'close'])->middleware('throttle:5,1')->name('store-data.close');
            Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
            Route::post('notifications/read', [NotificationController::class, 'read'])->name('notifications.read');
            Route::get('places', [DeliveryController::class, 'places'])->name('places.index');
            // Liste officielle des communes et quartiers où situer un point de départ
            Route::get('places/departure', [DeliveryOptionsController::class, 'departurePlaces'])->name('places.departure');

            // ── Commandes ──
            $view = 'permission:'.Permission::OrdersView->value;
            $manage = 'permission:'.Permission::OrdersManage->value;
            $confirm = 'permission:'.Permission::OrdersConfirm->value;
            Route::middleware($view)->group(function () {
                Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
                // Bandeau « Livreurs disponibles maintenant » des entreprises Jibiat connectées (contrat 1.26)
                Route::get('orders/carrier-availability', [DeliveryOptionsController::class, 'availability'])->name('orders.carrier-availability');
                Route::get('orders/{order}', [OrderController::class, 'show'])->whereNumber('order')->name('orders.show');
                Route::get('orders/{order}/invoice', [OrderController::class, 'invoice'])->whereNumber('order')->name('orders.invoice');
                Route::get('orders/{order}/label', [OrderController::class, 'label'])->whereNumber('order')->name('orders.label');
                Route::get('orders/{order}/expedition/receipt', [ExpeditionController::class, 'receipt'])->whereNumber('order')->name('orders.expedition.receipt');
                Route::get('orders/labels', [OrderController::class, 'labels'])->name('orders.labels');
                // Étiquettes pré-imprimées : stock, lots et PDF à imprimer
                Route::get('parcel-labels', [ParcelLabelController::class, 'index'])->name('parcel-labels.index');
                Route::get('parcel-labels/lookup', [ParcelLabelController::class, 'lookup'])->middleware('throttle:60,1')->name('parcel-labels.lookup');
                Route::get('parcel-labels/batches/{batch}/pdf', [ParcelLabelController::class, 'pdf'])->whereNumber('batch')->name('parcel-labels.pdf');
                Route::get('orders/export', [OrderController::class, 'export'])->name('orders.export');
                Route::post('orders/{order}/notes', [OrderController::class, 'note'])->whereNumber('order')->name('orders.notes');
                Route::get('delivery-zones', [DeliveryController::class, 'zones'])->name('zones.index');
                Route::get('delivery-rates', [DeliveryRatesController::class, 'show'])->name('delivery-rates.show');
                Route::get('delivery-rates/places/{place}', [DeliveryRatesController::class, 'children'])->whereNumber('place')->name('delivery-rates.children');
            });
            Route::middleware($manage)->group(function () {
                Route::get('returns', [ReturnController::class, 'index'])->name('returns.index');
                Route::get('orders/{order}/returns', [ReturnController::class, 'forOrder'])->whereNumber('order')->name('orders.returns.index');
                Route::post('orders/{order}/returns', [ReturnController::class, 'store'])->whereNumber('order')->name('orders.returns.store');
                Route::post('returns/{return}/receive', [ReturnController::class, 'receive'])->whereNumber('return')->name('returns.receive');
                Route::post('returns/{return}/cancel', [ReturnController::class, 'cancel'])->whereNumber('return')->name('returns.cancel');
                Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
                // Liste : plusieurs commandes à la fois (livreur, statut, WhatsApp)
                Route::post('orders/bulk', [OrderController::class, 'bulk'])->name('orders.bulk');
                // Étiquette pré-imprimée scannée : reliée à la commande, ou détachée ; nouveau lot à imprimer
                Route::post('orders/{order}/parcel-labels', [ParcelLabelController::class, 'attach'])->whereNumber('order')->middleware('throttle:60,1')->name('orders.parcel-labels.attach');
                Route::delete('orders/{order}/parcel-labels/{label}', [ParcelLabelController::class, 'detach'])->whereNumber(['order', 'label'])->name('orders.parcel-labels.detach');
                Route::post('parcel-labels/batches', [ParcelLabelController::class, 'batch'])->middleware('throttle:10,1')->name('parcel-labels.batches');
                // Courses sans catalogue : une course rapide, ou un fichier CSV ou Excel (aperçu puis création)
                Route::post('orders/quick', [OrderImportController::class, 'quick'])->middleware('throttle:60,1')->name('orders.quick');
                Route::get('orders/import/template', [OrderImportController::class, 'template'])->name('orders.import.template');
                Route::post('orders/import', [OrderImportController::class, 'store'])->middleware('throttle:20,1')->name('orders.import');
                Route::post('orders/parse', [OrderController::class, 'parse'])->name('orders.parse');
                Route::post('orders/draft', [OrderController::class, 'draft'])->middleware('throttle:30,1')->name('orders.draft');
                // Saisie : qui peut livrer ce quartier et à quel prix, zones et tarifs d'une entreprise de livraison
                Route::post('orders/delivery-options', DeliveryOptionsController::class)->name('orders.delivery-options');
                Route::post('orders/delivery-options/departures', [DeliveryOptionsController::class, 'addDeparture'])->middleware('throttle:20,1')->name('orders.delivery-options.departures');
                Route::put('orders/delivery-options/departure', [DeliveryOptionsController::class, 'departure'])->name('orders.delivery-options.departure');
                Route::get('orders/delivery-options/places', [DeliveryOptionsController::class, 'places'])->name('orders.delivery-options.places');
                Route::get('orders/delivery-options/cities', [DeliveryOptionsController::class, 'cities'])->name('orders.delivery-options.cities');
                Route::get('orders/delivery-options/carriers/{carrier}', [DeliveryOptionsController::class, 'tariffs'])->whereNumber('carrier')->name('orders.delivery-options.tariffs');
                // Tarifs d'une entreprise de Jibiat depuis le point de départ de la boutique (contrat 1.24)
                Route::get('carrier-tariffs', [CarrierTariffController::class, 'show'])->middleware('throttle:60,1')->name('carrier-tariffs.show');
                Route::post('orders/{order}/status', [OrderController::class, 'transition'])->whereNumber('order')->name('orders.status');
                Route::post('orders/{order}/payments', [OrderController::class, 'payment'])->whereNumber('order')->name('orders.payments');
                // Reçu de paiement envoyé sur WhatsApp : la photo, et « Je ne le vois pas »
                Route::get('orders/{order}/payment-proof', [OrderController::class, 'paymentProof'])->whereNumber('order')->name('orders.payment-proof');
                Route::post('orders/{order}/payment-proof/reject', [OrderController::class, 'rejectPaymentProof'])->whereNumber('order')->name('orders.payment-proof.reject');
                // Wave à la livraison signalé par le livreur : « Paiement reçu » ou « Je ne le vois pas »
                Route::post('orders/{order}/wave-door/{decision}', [OrderController::class, 'waveDoor'])->whereNumber('order')->whereIn('decision', ['accept', 'reject'])->name('orders.wave-door');
                // Expédition vers une autre ville : dépôt à la gare, colis récupéré
                Route::post('orders/{order}/expedition', [ExpeditionController::class, 'store'])->whereNumber('order')->name('orders.expedition');
                Route::post('orders/{order}/expedition/collected', [ExpeditionController::class, 'collected'])->whereNumber('order')->name('orders.expedition.collected');
                // Quartier manquant : signalé à la plateforme (le référentiel est commun, plus d'ajout libre)
                Route::post('places/reports', [DeliveryController::class, 'reportPlace'])->middleware('throttle:20,1')->name('places.reports.store');
                // Prix tapé dans une commande, retenu pour la suite (commune, quartier, expéditions)
                Route::post('delivery-rates/remember', [DeliveryRatesController::class, 'remember'])->name('delivery-rates.remember');
                Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
                Route::put('customers/{customer}', [CustomerController::class, 'update'])->whereNumber('customer')->name('customers.update');
                Route::post('customers/{customer}/loyalty', [LoyaltyController::class, 'adjust'])->whereNumber('customer')->name('customers.loyalty');
                Route::post('customers/{customer}/blacklist', [CustomerController::class, 'blacklist'])->whereNumber('customer')->name('customers.blacklist');
                Route::delete('customers/{customer}/blacklist', [CustomerController::class, 'unblacklist'])->whereNumber('customer')->name('customers.unblacklist');
            });
            // Modification : gestionnaire, ou agent de confirmation tant que la commande est à confirmer (contrôle dans le contrôleur)
            Route::put('orders/{order}', [OrderController::class, 'update'])->whereNumber('order')
                ->middleware('permission:'.Permission::OrdersManage->value.'|'.Permission::OrdersConfirm->value)->name('orders.update');
            Route::middleware($confirm)->group(function () {
                Route::get('orders/confirmation-queue', [OrderController::class, 'queue'])->name('orders.queue');
                Route::post('orders/{order}/confirmations', [OrderController::class, 'confirmation'])->whereNumber('order')->name('orders.confirmations');
                // Demande de confirmation par WhatsApp (boutons Confirmer / Annuler), depuis le numéro de la boutique
                Route::post('orders/{order}/whatsapp-confirmation', [OrderController::class, 'whatsappConfirmation'])->whereNumber('order')->name('orders.whatsapp-confirmation');
            });

            // ── Clients ──
            // Boîte « Messages » : l'équipe qui saisit ou confirme les commandes
            Route::middleware('permission:'.Permission::OrdersManage->value.'|'.Permission::OrdersConfirm->value)->group(function () {
                Route::get('conversations', [ConversationController::class, 'index'])->name('conversations.index');
                Route::get('conversations/unread', [ConversationController::class, 'unread'])->name('conversations.unread');
                Route::get('conversations/{conversation}', [ConversationController::class, 'show'])->whereNumber('conversation')->name('conversations.show');
                Route::get('conversations/{conversation}/messages', [ConversationController::class, 'older'])->whereNumber('conversation')->name('conversations.older');
                Route::get('conversations/{conversation}/messages/{message}/photo', [ConversationController::class, 'photo'])->whereNumber(['conversation', 'message'])->middleware('throttle:120,1')->name('conversations.photo');
                Route::post('conversations/{conversation}/messages', [ConversationController::class, 'reply'])->whereNumber('conversation')->name('conversations.reply');
                Route::post('conversations/{conversation}/recap', [ConversationController::class, 'recap'])->whereNumber('conversation')->middleware('throttle:20,1')->name('conversations.recap');
                Route::post('conversations/{conversation}/recap/confirm', [ConversationController::class, 'confirmRecap'])->whereNumber('conversation')->middleware('throttle:20,1')->name('conversations.recap.confirm');
                Route::post('conversations/{conversation}/suggest', [ConversationController::class, 'suggest'])->whereNumber('conversation')->middleware('throttle:30,1')->name('conversations.suggest');
            });
            Route::middleware('permission:'.Permission::CustomersView->value)->group(function () {
                Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
                Route::get('customers/summary', [CustomerController::class, 'summary'])->name('customers.summary');
                Route::get('customers/{customer}/relaunch', [CustomerController::class, 'relaunch'])->whereNumber('customer')->name('customers.relaunch');
                Route::get('customers/{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('customers.show');
                Route::get('customers/elsewhere', [CustomerController::class, 'elsewhere'])->name('customers.elsewhere');
            });

            // ── Transporteurs et expéditions ──
            Route::middleware('permission:'.Permission::CarriersManage->value)->group(function () {
                Route::get('carriers', [CarrierController::class, 'index'])->name('carriers.index');
                Route::post('carriers/delivery-app', [CarrierController::class, 'connectDeliveryApp'])->middleware('throttle:10,1')->name('carriers.delivery-app');
                // Annuaire de Jibiat et connexion en un clic (contrat « directory » et « connect-token »)
                Route::get('carriers/directory', [CarrierController::class, 'directory'])->name('carriers.directory');
                Route::post('carriers/connect/start', [CarrierController::class, 'connectStart'])->middleware('throttle:20,1')->name('carriers.connect.start');
                Route::post('carriers/connect/finish', [CarrierController::class, 'connectFinish'])->middleware('throttle:10,1')->name('carriers.connect.finish');
                Route::post('carriers/connect/direct', [CarrierController::class, 'connectDirect'])->middleware('throttle:20,1')->name('carriers.connect.direct');
                Route::post('carrier-tariffs/requests', [CarrierTariffController::class, 'request'])->middleware('throttle:20,1')->name('carrier-tariffs.requests');
                Route::post('carriers/requests/{carrierRequest}/refresh', [CarrierController::class, 'refreshRequest'])->whereNumber('carrierRequest')->middleware('throttle:20,1')->name('carriers.requests.refresh');
                Route::delete('carriers/requests/{carrierRequest}', [CarrierController::class, 'cancelRequest'])->whereNumber('carrierRequest')->name('carriers.requests.cancel');
                Route::post('carriers/manual', [CarrierController::class, 'connectManual'])->name('carriers.manual');
                Route::patch('carriers/{carrier}', [CarrierController::class, 'update'])->whereNumber('carrier')->name('carriers.update');
                Route::delete('carriers/{carrier}', [CarrierController::class, 'destroy'])->whereNumber('carrier')->name('carriers.destroy');
                Route::get('carriers/{carrier}/zones', [CarrierController::class, 'zones'])->whereNumber('carrier')->name('carriers.zones');
                Route::put('carriers/{carrier}/zones', [CarrierController::class, 'updateZones'])->whereNumber('carrier')->name('carriers.zones.update');
                // Grille de tarifs : zones créées par le marchand (entreprise sans API), prix par zone
                Route::post('carriers/{carrier}/tariff-zones', [CarrierController::class, 'storeZone'])->whereNumber('carrier')->name('carriers.tariff-zones.store');
                Route::patch('carrier-zones/{zone}', [CarrierController::class, 'updateZone'])->whereNumber('zone')->name('carrier-zones.update');
                Route::delete('carrier-zones/{zone}', [CarrierController::class, 'destroyZone'])->whereNumber('zone')->name('carrier-zones.destroy');
                Route::post('carriers/{carrier}/sync', [CarrierController::class, 'sync'])->whereNumber('carrier')->middleware('throttle:10,1')->name('carriers.sync');
                Route::get('carriers/{carrier}/report', [CarrierController::class, 'report'])->whereNumber('carrier')->middleware('throttle:30,1')->name('carriers.report');
                Route::get('carriers/{carrier}/company-settings', [CarrierController::class, 'companySettings'])->whereNumber('carrier')->middleware('throttle:30,1')->name('carriers.company-settings');
                Route::put('carriers/{carrier}/pickup-location', [CarrierController::class, 'savePickupLocation'])->whereNumber('carrier')->middleware('throttle:30,1')->name('carriers.pickup-location');
                Route::put('carriers/{carrier}/report-schedule', [CarrierController::class, 'saveReportSchedule'])->whereNumber('carrier')->middleware('throttle:30,1')->name('carriers.report-schedule');
                Route::get('carriers/{carrier}/stock', [CarrierController::class, 'stock'])->whereNumber('carrier')->middleware('throttle:30,1')->name('carriers.stock');
                Route::post('carriers/{carrier}/hubs', [CarrierController::class, 'linkHub'])->whereNumber('carrier')->name('carriers.hubs');
                Route::post('carriers/{carrier}/stock/products', [CarrierController::class, 'declareProduct'])->whereNumber('carrier')->middleware('throttle:60,1')->name('carriers.stock.products');
                Route::post('carriers/{carrier}/stock/align', [CarrierController::class, 'alignStock'])->whereNumber('carrier')->middleware('throttle:60,1')->name('carriers.stock.align');
                Route::get('carriers/{carrier}/stock/movements', [CarrierController::class, 'stockMovements'])->whereNumber('carrier')->middleware('throttle:30,1')->name('carriers.stock.movements');
                Route::get('carriers/{carrier}/arrivals', [CarrierArrivalController::class, 'index'])->whereNumber('carrier')->middleware('throttle:30,1')->name('carriers.arrivals.index');
                Route::post('carriers/{carrier}/arrivals', [CarrierArrivalController::class, 'store'])->whereNumber('carrier')->middleware('throttle:30,1')->name('carriers.arrivals.store');
                Route::patch('carriers/{carrier}/arrivals/{arrival}', [CarrierArrivalController::class, 'update'])->whereNumber(['carrier', 'arrival'])->middleware('throttle:30,1')->name('carriers.arrivals.update');
                Route::post('carriers/{carrier}/arrivals/{arrival}/cancel', [CarrierArrivalController::class, 'cancel'])->whereNumber(['carrier', 'arrival'])->middleware('throttle:30,1')->name('carriers.arrivals.cancel');
                Route::get('carrier-payouts', [CarrierController::class, 'payouts'])->name('carriers.payouts');
                Route::get('carrier-balances', [CarrierBalanceController::class, 'index'])->name('carriers.balances');
                Route::get('carrier-balances/{carrier}', [CarrierBalanceController::class, 'show'])->whereNumber('carrier')->name('carriers.balances.show');
                Route::get('carrier-balances/{carrier}/export', [CarrierBalanceController::class, 'export'])->whereNumber('carrier')->name('carriers.balances.export');
                Route::post('carriers/{carrier}/payouts', [CarrierBalanceController::class, 'storePayout'])->whereNumber('carrier')->name('carriers.payouts.store');
                // Contrat 1.16 : solde tenu par l'entreprise de livraison et moyens de paiement du marchand chez elle
                Route::controller(CarrierMoneyController::class)->middleware('throttle:30,1')->group(function () {
                    Route::get('carriers/{carrier}/money', 'show')->whereNumber('carrier')->name('carriers.money');
                    Route::post('carriers/{carrier}/payment-methods', 'store')->whereNumber('carrier')->name('carriers.payment-methods.store');
                    Route::patch('carriers/{carrier}/payment-methods/{method}', 'update')->whereNumber(['carrier', 'method'])->name('carriers.payment-methods.update');
                    Route::delete('carriers/{carrier}/payment-methods/{method}', 'destroy')->whereNumber(['carrier', 'method'])->name('carriers.payment-methods.destroy');
                    Route::post('carriers/{carrier}/payment-methods/{method}/preferred', 'prefer')->whereNumber(['carrier', 'method'])->name('carriers.payment-methods.prefer');
                });
            });
            Route::middleware('permission:'.Permission::ShipmentsManage->value)->group(function () {
                Route::get('carriers/active', [CarrierController::class, 'index'])->name('carriers.active');
                Route::get('shipments', [ShipmentController::class, 'index'])->name('shipments.index');
                Route::get('orders/{order}/shipping-quotes', [ShipmentController::class, 'quotes'])->whereNumber('order')->name('shipments.quotes');
                Route::get('orders/{order}/returning-parcels', [ShipmentController::class, 'returningParcels'])->whereNumber('order')->middleware('throttle:60,1')->name('shipments.returning-parcels');
                Route::post('orders/{order}/shipments', [ShipmentController::class, 'store'])->whereNumber('order')->name('shipments.store');
                Route::post('shipments/{shipment}/cancel', [ShipmentController::class, 'cancel'])->whereNumber('shipment')->name('shipments.cancel');
                // Actions sur la course chez l'entreprise de livraison (Delivery App)
                Route::patch('shipments/{shipment}/carrier', [ShipmentController::class, 'updateAtCarrier'])->whereNumber('shipment')->middleware('throttle:30,1')->name('shipments.carrier-update');
                Route::post('shipments/{shipment}/carrier-preview', [ShipmentController::class, 'previewAtCarrier'])->whereNumber('shipment')->middleware('throttle:30,1')->name('shipments.carrier-preview');
                Route::post('shipments/{shipment}/decision', [ShipmentController::class, 'decide'])->whereNumber('shipment')->middleware('throttle:30,1')->name('shipments.decision');
                Route::post('shipments/{shipment}/reschedule', [ShipmentController::class, 'reschedule'])->whereNumber('shipment')->middleware('throttle:30,1')->name('shipments.reschedule');
                Route::post('shipments/{shipment}/return-request', [ShipmentController::class, 'requestReturn'])->whereNumber('shipment')->middleware('throttle:30,1')->name('shipments.return-request');
                Route::post('shipments/{shipment}/notes', [ShipmentController::class, 'note'])->whereNumber('shipment')->middleware('throttle:30,1')->name('shipments.notes');
                Route::post('shipments/{shipment}/rating', [ShipmentController::class, 'rate'])->whereNumber('shipment')->middleware('throttle:30,1')->name('shipments.rating');
                Route::post('shipments/{shipment}/status', [ShipmentController::class, 'status'])->whereNumber('shipment')->name('shipments.status');
                Route::post('shipments/{shipment}/refresh', [ShipmentController::class, 'refresh'])->whereNumber('shipment')->middleware('throttle:30,1')->name('shipments.refresh');
                Route::get('shipments/{shipment}/message', [ShipmentController::class, 'message'])->whereNumber('shipment')->name('shipments.message');
                Route::post('shipments/{shipment}/assign', [ShipmentController::class, 'assign'])->whereNumber('shipment')->name('shipments.assign');
                Route::get('shipments/{shipment}/proof', [ShipmentController::class, 'proof'])->whereNumber('shipment')->name('shipments.proof');
                Route::post('shipments/carrier-labels', [ShipmentController::class, 'carrierLabels'])->middleware('throttle:30,1')->name('shipments.carrier-labels');
                Route::get('shipments/{shipment}/label', [ShipmentController::class, 'label'])->whereNumber('shipment')->name('shipments.label');
                // Contrat 1.14 : colis retournés rapportés par un livreur de Jibiat, à confirmer
                Route::get('return-handovers', [ReturnHandoverController::class, 'index'])->middleware('throttle:30,1')->name('return-handovers.index');
                Route::post('return-handovers/{handover}/confirm', [ReturnHandoverController::class, 'confirm'])->whereNumber('handover')->middleware('throttle:30,1')->name('return-handovers.confirm');
                Route::post('return-handovers/{handover}/dispute', [ReturnHandoverController::class, 'dispute'])->whereNumber('handover')->middleware('throttle:30,1')->name('return-handovers.dispute');
                Route::get('shipping-rules', [ShippingRuleController::class, 'index'])->name('shipping-rules.index');
                Route::post('shipping-rules', [ShippingRuleController::class, 'store'])->name('shipping-rules.store');
                Route::put('shipping-rules/{rule}', [ShippingRuleController::class, 'update'])->whereNumber('rule')->name('shipping-rules.update');
                Route::delete('shipping-rules/{rule}', [ShippingRuleController::class, 'destroy'])->whereNumber('rule')->name('shipping-rules.destroy');
                Route::patch('shipping-rules', [ShippingRuleController::class, 'settings'])->name('shipping-rules.settings');
            });

            // ── Acompte automatique (avec ou sans paiement en ligne) ──
            Route::middleware('permission:'.Permission::PaymentsManage->value)->group(function () {
                Route::get('deposit-settings', [DepositSettingsController::class, 'show'])->name('deposit-settings.show');
                Route::put('deposit-settings', [DepositSettingsController::class, 'update'])->name('deposit-settings.update');
            });

            // ── Paiements en ligne ──
            Route::middleware(['permission:'.Permission::PaymentsManage->value, 'feature:online_payment'])->prefix('payments')->name('payments.')->group(function () {
                Route::get('settings', [PaymentSettingsController::class, 'show'])->name('settings');
                Route::patch('settings', [PaymentSettingsController::class, 'update'])->name('settings.update');
                Route::put('wave-link', [PaymentSettingsController::class, 'waveLink'])->name('wave-link');
                Route::post('accounts', [PaymentSettingsController::class, 'storeAccount'])->name('accounts.store');
                Route::patch('accounts/{account}', [PaymentSettingsController::class, 'updateAccount'])->whereNumber('account')->name('accounts.update');
                Route::delete('accounts/{account}', [PaymentSettingsController::class, 'destroyAccount'])->whereNumber('account')->name('accounts.destroy');
                Route::put('routes', [PaymentSettingsController::class, 'routes'])->name('routes');
                Route::get('simulator', [PaymentSettingsController::class, 'simulator'])->name('simulator');
                Route::get('report', [PaymentSettingsController::class, 'report'])->name('report');
            });
            Route::post('orders/{order}/new-date-message', [OrderController::class, 'newDateMessage'])->whereNumber('order')
                ->middleware(['permission:'.Permission::OrdersManage->value, 'throttle:30,1'])->name('orders.new-date-message');
            Route::post('orders/{order}/payment-links', [OrderPaymentController::class, 'link'])->whereNumber('order')
                ->middleware(['permission:'.Permission::OrdersManage->value, 'feature:online_payment'])->name('orders.payment-links');
            Route::post('orders/{order}/refunds', [OrderPaymentController::class, 'refund'])->whereNumber('order')
                ->middleware('permission:'.Permission::PaymentsManage->value)->name('orders.refunds');

            // ── Promotions : codes promo, ventes flash, livraison offerte, prix par quantité ──
            Route::middleware('permission:'.Permission::StoreManage->value)->group(function () {
                Route::get('promotions', [PromotionController::class, 'index'])->name('promotions.index');
                Route::post('promotions', [PromotionController::class, 'store'])->name('promotions.store');
                Route::put('promotions/{discount}', [PromotionController::class, 'update'])->whereNumber('discount')->name('promotions.update');
                Route::delete('promotions/{discount}', [PromotionController::class, 'destroy'])->whereNumber('discount')->name('promotions.destroy');
                Route::patch('promotions/settings', [PromotionController::class, 'settings'])->name('promotions.settings');
                // Menu Boost : connexion Facebook, pixel vérifié, produits à booster, commandes venues des boosts
                Route::get('marketing/boost', [BoostController::class, 'show'])->middleware('feature:boost')->name('boost.show');
                // Assistant Boost : la pub créée et suivie depuis l'application
                Route::middleware(['feature:boost', 'feature:boost_ads'])->group(function () {
                    Route::get('marketing/boost/setup', [BoostAdsController::class, 'setup'])->name('boost.setup');
                    Route::post('marketing/boost/texts', [BoostController::class, 'texts'])->middleware('throttle:20,1')->name('boost.texts');
                    Route::post('marketing/boost/audience', [BoostAdsController::class, 'audience'])->middleware('throttle:30,1')->name('boost.audience');
                    Route::post('marketing/boost/returning', [BoostAdsController::class, 'returning'])->middleware('throttle:30,1')->name('boost.returning');
                    Route::get('marketing/boost/interests', [BoostAdsController::class, 'interests'])->middleware('throttle:60,1')->name('boost.interests');
                    Route::get('marketing/boost/posts', [BoostAdsController::class, 'posts'])->middleware('throttle:30,1')->name('boost.posts');
                    Route::post('marketing/boost/video', [BoostAdsController::class, 'startVideo'])->middleware('throttle:10,1')->name('boost.video.start');
                    Route::post('marketing/boost/video/part', [BoostAdsController::class, 'sendVideo'])->middleware('throttle:240,1')->name('boost.video.part');
                    Route::get('marketing/boost/video/{video}', [BoostAdsController::class, 'video'])->whereNumber('video')->middleware('throttle:60,1')->name('boost.video.show');
                    Route::get('marketing/boosts', [BoostAdsController::class, 'index'])->name('boosts.index');
                    Route::post('marketing/boosts', [BoostAdsController::class, 'store'])->middleware('throttle:10,1')->name('boosts.store');
                    Route::post('marketing/boosts/{boost}/action', [BoostAdsController::class, 'action'])->whereNumber('boost')->middleware('throttle:20,1')->name('boosts.action');
                    Route::get('marketing/boosts/{boost}/insights', [BoostAdsController::class, 'insights'])->whereNumber('boost')->middleware('throttle:30,1')->name('boosts.insights');
                    Route::delete('marketing/boosts/failed', [BoostAdsController::class, 'clearFailed'])->middleware('throttle:20,1')->name('boosts.clear-failed');
                    Route::delete('marketing/boosts/{boost}', [BoostAdsController::class, 'destroy'])->whereNumber('boost')->middleware('throttle:20,1')->name('boosts.destroy');
                });
                Route::get('marketing/tracking', [TrackingController::class, 'show'])->name('tracking.show');
                Route::put('marketing/tracking', [TrackingController::class, 'update'])->name('tracking.update');
                Route::post('marketing/catalog-feed/renew', [TrackingController::class, 'renewFeed'])->middleware('feature:meta_catalog')->name('catalog-feed.renew');
                // Pixel et catalogue Meta branchés en un clic (connexion Facebook)
                Route::post('marketing/tracking/meta/connect', [TrackingController::class, 'metaConnect'])->middleware('feature:meta_connect')->name('tracking.meta.connect');
                Route::get('marketing/tracking/meta/relay/{relay}', [TrackingController::class, 'metaRelay'])->where('relay', '[a-f0-9]{48}')->middleware(['feature:meta_connect', 'throttle:60,1'])->name('tracking.meta.relay');
                Route::get('marketing/tracking/meta/{key}', [TrackingController::class, 'metaPending'])->where('key', '[A-Za-z0-9]{40}')->middleware('feature:meta_connect')->name('tracking.meta.pending');
                Route::post('marketing/tracking/meta/{key}', [TrackingController::class, 'metaSetup'])->where('key', '[A-Za-z0-9]{40}')->middleware('throttle:10,1')->middleware('feature:meta_connect')->name('tracking.meta.setup');
                Route::delete('marketing/tracking/meta', [TrackingController::class, 'metaDisconnect'])->middleware('feature:meta_connect')->name('tracking.meta.disconnect');
                Route::get('message-texts', [MessageTextController::class, 'index'])->name('message-texts.index');
                Route::put('message-texts', [MessageTextController::class, 'update'])->name('message-texts.update');
                Route::post('message-texts/preview', [MessageTextController::class, 'preview'])->name('message-texts.preview');
                Route::get('loyalty', [LoyaltyController::class, 'show'])->middleware('feature:loyalty')->name('loyalty.show');
                Route::put('loyalty', [LoyaltyController::class, 'update'])->middleware('feature:loyalty')->name('loyalty.update');
                Route::get('campaigns', [CampaignController::class, 'index'])->middleware('feature:whatsapp_campaigns')->name('campaigns.index');
                Route::post('campaigns/preview', [CampaignController::class, 'preview'])->middleware('feature:whatsapp_campaigns')->name('campaigns.preview');
                Route::post('campaigns', [CampaignController::class, 'store'])->middleware('feature:whatsapp_campaigns')->name('campaigns.store');
                Route::put('campaigns/{campaign}', [CampaignController::class, 'update'])->whereNumber('campaign')->middleware('feature:whatsapp_campaigns')->name('campaigns.update');
                Route::post('campaigns/{campaign}/send', [CampaignController::class, 'send'])->whereNumber('campaign')->middleware('throttle:10,1')->middleware('feature:whatsapp_campaigns')->name('campaigns.send');
                Route::delete('campaigns/{campaign}', [CampaignController::class, 'destroy'])->whereNumber('campaign')->middleware('feature:whatsapp_campaigns')->name('campaigns.destroy');
                Route::get('social', [SocialController::class, 'index'])->middleware('feature:any,social_meta,social_tiktok')->name('social.index');
                Route::post('social/connect/{provider}', [SocialController::class, 'connect'])->whereIn('provider', ['meta', 'tiktok'])->middleware('feature:any,social_meta,social_tiktok')->name('social.connect');
                Route::get('social/pages/{key}', [SocialController::class, 'pages'])->middleware('feature:any,social_meta,social_tiktok')->name('social.pages');
                Route::post('social/pages/{key}', [SocialController::class, 'choosePage'])->middleware('feature:any,social_meta,social_tiktok')->name('social.pages.choose');
                Route::post('social/tiktok/{key}', [SocialController::class, 'confirmTikTok'])->middleware('feature:any,social_meta,social_tiktok')->name('social.tiktok.confirm');
                Route::delete('social/accounts/{network}', [SocialController::class, 'disconnect'])->whereIn('network', ['facebook', 'instagram', 'tiktok'])->middleware('feature:any,social_meta,social_tiktok')->name('social.disconnect');
                Route::post('products/{product}/social/captions', [SocialController::class, 'captions'])->whereNumber('product')->middleware('throttle:20,1')->middleware('feature:any,social_meta,social_tiktok')->name('social.captions');
                Route::post('products/{product}/social/posts', [SocialController::class, 'publish'])->whereNumber('product')->middleware('throttle:20,1')->middleware('feature:any,social_meta,social_tiktok')->name('social.publish');
                Route::post('social/posts/{post}/retry', [SocialController::class, 'retry'])->whereNumber('post')->middleware('throttle:10,1')->middleware('feature:any,social_meta,social_tiktok')->name('social.retry');
                Route::delete('social/posts/{post}', [SocialController::class, 'cancel'])->whereNumber('post')->middleware('feature:any,social_meta,social_tiktok')->name('social.cancel');
                Route::get('reviews', [ReviewController::class, 'index'])->middleware('feature:reviews')->name('reviews.index');
                Route::post('reviews/{review}/publish', [ReviewController::class, 'publish'])->whereNumber('review')->middleware('feature:reviews')->name('reviews.publish');
                Route::post('reviews/{review}/hide', [ReviewController::class, 'hide'])->whereNumber('review')->middleware('feature:reviews')->name('reviews.hide');
                Route::delete('reviews/{review}', [ReviewController::class, 'destroy'])->whereNumber('review')->middleware('feature:reviews')->name('reviews.destroy');
            });
            Route::get('products/{product}/volume-prices', [PricingController::class, 'volumePrices'])->whereNumber('product')
                ->middleware('permission:'.Permission::ProductsView->value)->name('products.volume-prices');
            Route::put('products/{product}/volume-prices', [PricingController::class, 'updateVolumePrices'])->whereNumber('product')
                ->middleware('permission:'.Permission::ProductsManage->value)->name('products.volume-prices.update');
            Route::post('products/{product}/share', [ShareController::class, 'product'])->whereNumber('product')
                ->middleware('permission:'.Permission::ProductsView->value)->name('products.share');
            Route::post('orders/pricing', [PricingController::class, 'quote'])
                ->middleware('permission:'.Permission::OrdersManage->value.'|'.Permission::OrdersConfirm->value)->name('orders.pricing');

            // ── WhatsApp de la boutique et paniers abandonnés ──
            Route::middleware('permission:'.Permission::StoreManage->value)->group(function () {
                Route::get('whatsapp', [WhatsAppController::class, 'show'])->name('whatsapp.show');
                Route::put('whatsapp', [WhatsAppController::class, 'update'])->name('whatsapp.update');
                Route::post('whatsapp/embedded', [WhatsAppController::class, 'connectEmbedded'])->middleware('throttle:login')->middleware('feature:whatsapp_embedded')->name('whatsapp.embedded');
                Route::delete('whatsapp', [WhatsAppController::class, 'destroy'])->name('whatsapp.destroy');
                Route::post('whatsapp/health', [WhatsAppController::class, 'health'])->middleware('throttle:6,1')->name('whatsapp.health');
                // WhatsApp relié par QR code (comme WhatsApp Web) pour la boîte Messages
                Route::get('whatsapp/link', [WhatsAppLinkController::class, 'show'])->middleware('feature:whatsapp_qr')->name('whatsapp.link.show');
                Route::post('whatsapp/link', [WhatsAppLinkController::class, 'start'])->middleware('throttle:20,1')->middleware('feature:whatsapp_qr')->name('whatsapp.link.start');
                Route::post('whatsapp/link/pair', [WhatsAppLinkController::class, 'pair'])->middleware('throttle:10,1')->middleware('feature:whatsapp_qr')->name('whatsapp.link.pair');
                Route::delete('whatsapp/link', [WhatsAppLinkController::class, 'destroy'])->name('whatsapp.link.destroy');
                // Vendre sur WhatsApp : réponses automatiques et catalogue
                Route::get('whatsapp/sales', [WhatsAppSalesController::class, 'show'])->name('whatsapp.sales.show');
                Route::put('whatsapp/sales', [WhatsAppSalesController::class, 'update'])->name('whatsapp.sales.update');
                Route::put('whatsapp/models', [WhatsAppSalesController::class, 'models'])->name('whatsapp.models.update');
                Route::get('whatsapp/bot', [ReplyBotController::class, 'show'])->middleware('feature:reply_bot')->name('whatsapp.bot.show');
                Route::put('whatsapp/bot', [ReplyBotController::class, 'update'])->middleware('feature:reply_bot')->name('whatsapp.bot.update');
                Route::post('whatsapp/bot/scenarios', [ReplyBotController::class, 'store'])->middleware('feature:reply_bot')->name('whatsapp.bot.scenarios.store');
                Route::put('whatsapp/bot/scenarios/{scenario}', [ReplyBotController::class, 'scenario'])->whereNumber('scenario')->middleware('feature:reply_bot')->name('whatsapp.bot.scenarios.update');
                Route::delete('whatsapp/bot/scenarios/{scenario}', [ReplyBotController::class, 'destroy'])->whereNumber('scenario')->middleware('feature:reply_bot')->name('whatsapp.bot.scenarios.destroy');
                Route::put('whatsapp/recap', [WhatsAppSalesController::class, 'recap'])->name('whatsapp.recap.update');
                Route::put('whatsapp/cart-flow', [WhatsAppSalesController::class, 'cartFlow'])->name('whatsapp.cart-flow.update');
                Route::put('whatsapp/catalog/visible', [WhatsAppSalesController::class, 'catalogVisible'])->middleware('throttle:10,1')->name('whatsapp.catalog.visible');
                // Connexion WhatsApp depuis l'application installée : la fenêtre Facebook dépose son résultat ici
                Route::post('whatsapp/connect-session', [WhatsAppConnectSessionController::class, 'register'])->middleware('throttle:20,1')->name('whatsapp.connect-session.register');
                Route::get('whatsapp/connect-session/{key}', [WhatsAppConnectSessionController::class, 'show'])->where('key', '[A-Za-z0-9]{32,64}')->middleware('throttle:120,1')->name('whatsapp.connect-session.show');
            });
            Route::middleware('permission:'.Permission::OrdersManage->value)->group(function () {
                Route::get('carts/abandoned', [WhatsAppController::class, 'abandonedCarts'])->name('carts.abandoned');
                Route::post('carts/{cart}/recovery', [WhatsAppController::class, 'markRecovered'])->whereNumber('cart')->name('carts.recovery');

                // Vente en live : préparation, écran du live, mode assistant, bilan
                Route::get('lives', [LiveController::class, 'index'])->middleware('feature:live')->name('lives.index');
                Route::post('lives', [LiveController::class, 'store'])->middleware('feature:live')->name('lives.store');
                Route::get('lives/variants', [LiveController::class, 'variants'])->middleware('feature:live')->name('lives.variants');
                Route::get('lives/brand', [LiveController::class, 'brand'])->middleware('feature:live')->name('lives.brand');
                Route::get('lives/{session}', [LiveController::class, 'show'])->whereNumber('session')->middleware('feature:live')->middleware('cache.headers:private;no_cache;etag')->name('lives.show');
                Route::put('lives/{session}', [LiveController::class, 'update'])->whereNumber('session')->middleware('feature:live')->name('lives.update');
                Route::post('lives/{session}/items', [LiveController::class, 'addItems'])->whereNumber('session')->middleware('feature:live')->name('lives.items');
                Route::post('lives/{session}/start', [LiveController::class, 'start'])->whereNumber('session')->middleware('feature:live')->name('lives.start');
                // Live en images : écrans reliés, mode d'affichage, affichage (mode présentation), cartes à enregistrer
                Route::get('lives/screens', [LiveScreenController::class, 'index'])->middleware('feature:live,live_screens')->middleware('cache.headers:private;no_cache;etag')->name('lives.screens');
                Route::post('lives/screens/pair', [LiveScreenController::class, 'pair'])->middleware('throttle:20,1')->middleware('feature:live,live_screens')->name('lives.screens.pair');
                Route::post('lives/screens/link', [LiveScreenController::class, 'link'])->middleware('throttle:20,1')->middleware('feature:live,live_screens')->name('lives.screens.link');
                Route::post('lives/screens/{screen}/test', [LiveScreenController::class, 'test'])->whereNumber('screen')->middleware('feature:live,live_screens')->name('lives.screens.test');
                Route::delete('lives/screens/{screen}', [LiveScreenController::class, 'destroy'])->whereNumber('screen')->middleware('feature:live,live_screens')->name('lives.screens.destroy');
                Route::put('lives/{session}/show', [LiveScreenController::class, 'showSettings'])->whereNumber('session')->middleware('throttle:60,1')->middleware('feature:live,live_screens')->name('lives.show.settings');
                Route::post('lives/{session}/show/moment', [LiveScreenController::class, 'moment'])->whereNumber('session')->middleware('throttle:30,1')->middleware('feature:live,live_screens')->name('lives.show.moment');
                Route::post('lives/{session}/display', [LiveScreenController::class, 'mode'])->whereNumber('session')->middleware('throttle:120,1')->middleware('feature:live,live_screens')->name('lives.display');
                Route::post('lives/phone-style', [LiveScreenController::class, 'phoneStyle'])->middleware('feature:live,live_screens')->name('lives.phone-style');
                Route::get('lives/{session}/display', [LiveScreenController::class, 'display'])->whereNumber('session')->middleware('feature:live,live_screens')->middleware('cache.headers:private;no_cache;etag')->name('lives.display.show');
                Route::get('lives/{session}/cards', [LiveScreenController::class, 'cards'])->whereNumber('session')->middleware('throttle:30,1')->middleware('feature:live,live_screens')->name('lives.cards');
                Route::get('lives/cards/file', [LiveScreenController::class, 'file'])->middleware('throttle:120,1')->middleware('feature:live,live_screens')->name('lives.cards.file');
                Route::get('lives/{session}/cards.zip', [LiveScreenController::class, 'zip'])->whereNumber('session')->middleware('throttle:10,1')->middleware('feature:live,live_screens')->name('lives.cards.zip');
                Route::get('lives/{session}/pin', [LiveController::class, 'pin'])->whereNumber('session')->middleware('throttle:30,1')->middleware('feature:live')->name('lives.pin');
                Route::get('lives/pin/file', [LiveController::class, 'pinFile'])->middleware('throttle:120,1')->middleware('feature:live')->name('lives.pin.file');
                Route::post('lives/{session}/pin-ready', [LiveController::class, 'pinReady'])->whereNumber('session')->middleware('feature:live')->name('lives.pin-ready');
                Route::get('lives/stats', [LiveController::class, 'stats'])->middleware('feature:live')->name('lives.stats');
                Route::post('lives/intro-seen', [LiveController::class, 'introSeen'])->middleware('throttle:30,1')->middleware('feature:live')->name('lives.intro-seen');
                Route::put('lives/{session}/mystery', [LiveController::class, 'mystery'])->whereNumber('session')->middleware('throttle:60,1')->middleware('feature:live')->name('lives.mystery');
                Route::get('lives/{session}/bilan', [LiveScreenController::class, 'bilan'])->whereNumber('session')->middleware('feature:live')->name('lives.bilan');
                Route::post('lives/{session}/feature', [LiveController::class, 'feature'])->whereNumber('session')->middleware('throttle:120,1')->middleware('feature:live')->name('lives.feature');
                Route::post('lives/{session}/items/{item}/code', [LiveController::class, 'code'])->whereNumber(['session', 'item'])->middleware('throttle:120,1')->middleware('feature:live')->name('lives.code');
                Route::post('lives/{session}/items/{item}/flash', [LiveController::class, 'flash'])->whereNumber(['session', 'item'])->middleware('throttle:60,1')->middleware('feature:live')->name('lives.flash');
                Route::post('lives/{session}/duplicate', [LiveController::class, 'duplicate'])->whereNumber('session')->middleware('throttle:20,1')->middleware('feature:live')->name('lives.duplicate');
                Route::post('lives/{session}/end', [LiveController::class, 'end'])->whereNumber('session')->middleware('feature:live')->name('lives.end');
                Route::post('lives/{session}/stop-orders', [LiveController::class, 'stopOrders'])->whereNumber('session')->middleware('feature:live')->name('lives.stop-orders');
                Route::post('lives/{session}/reservations', [LiveController::class, 'reserve'])->whereNumber('session')->middleware('throttle:120,1')->middleware('feature:live')->name('lives.reserve');
                Route::post('lives/{session}/reservations/{reservation}/place', [LiveController::class, 'place'])->whereNumber(['session', 'reservation'])->middleware('throttle:60,1')->middleware('feature:live')->name('lives.place');
                Route::post('lives/{session}/reservations/{reservation}/cancel', [LiveController::class, 'cancel'])->whereNumber(['session', 'reservation'])->middleware('feature:live')->name('lives.cancel');
            });

            // ── Livreurs de la boutique ──
            Route::middleware('permission:'.Permission::CouriersManage->value)->group(function () {
                Route::get('couriers', [CourierController::class, 'index'])->name('couriers.index');
                Route::post('couriers', [CourierController::class, 'store'])->name('couriers.store');
                Route::patch('couriers/settings', [CourierController::class, 'settings'])->name('couriers.settings');
                Route::patch('couriers/{courier}', [CourierController::class, 'update'])->whereNumber('courier')->name('couriers.update');
                // Annuaire des livreurs inscrits au lien commun, demande, retrait de la demande, pièce d'identité
                Route::get('couriers/directory', [CourierController::class, 'directory'])->name('couriers.directory');
                Route::post('couriers/directory/{profile}/request', [CourierController::class, 'requestFromDirectory'])->whereNumber('profile')->middleware('throttle:30,1')->name('couriers.directory.request');
                Route::post('couriers/{courier}/cancel-request', [CourierController::class, 'cancelRequest'])->whereNumber('courier')->name('couriers.cancel-request');
                Route::get('couriers/{courier}/id-document', [CourierController::class, 'idDocument'])->whereNumber('courier')->name('couriers.id-document');
                Route::get('courier-profiles/{profile}/photo', [CourierController::class, 'profilePhoto'])->whereNumber('profile')->name('courier-profiles.photo');
                Route::post('couriers/{courier}/invitation', [CourierController::class, 'reinvite'])->whereNumber('courier')->name('couriers.reinvite');
                // Lien d'accès sans mot de passe à envoyer sur WhatsApp, et coupure de l'accès
                Route::post('couriers/{courier}/access-link', [CourierController::class, 'accessLink'])->whereNumber('courier')->middleware('throttle:30,1')->name('couriers.access-link');
                Route::post('couriers/{courier}/cut-access', [CourierController::class, 'cutAccess'])->whereNumber('courier')->name('couriers.cut-access');
                Route::post('couriers/{courier}/deactivate', [CourierController::class, 'deactivate'])->whereNumber('courier')->name('couriers.deactivate');
                Route::post('courier-pay-rules', [CourierController::class, 'storeRule'])->name('couriers.rules.store');
                Route::put('courier-pay-rules/{rule}', [CourierController::class, 'updateRule'])->whereNumber('rule')->name('couriers.rules.update');
                Route::delete('courier-pay-rules/{rule}', [CourierController::class, 'destroyRule'])->whereNumber('rule')->name('couriers.rules.destroy');
                Route::get('couriers/{courier}/earnings', [PayrollController::class, 'earnings'])->whereNumber('courier')->name('couriers.earnings');
                Route::post('couriers/{courier}/earnings', [PayrollController::class, 'adjust'])->whereNumber('courier')->name('couriers.earnings.adjust');
                Route::post('couriers/{courier}/payouts', [PayrollController::class, 'createPayout'])->whereNumber('courier')->name('couriers.payouts.store');
                Route::post('courier-payouts/{payout}/pay', [PayrollController::class, 'pay'])->whereNumber('payout')->name('couriers.payouts.pay');
                Route::post('courier-payouts/{payout}/cancel', [PayrollController::class, 'cancel'])->whereNumber('payout')->name('couriers.payouts.cancel');
            });
            // Caisse : gérant ou caissier
            Route::middleware('permission:'.Permission::CouriersManage->value.'|'.Permission::FinanceView->value)->group(function () {
                Route::get('cash', [CashController::class, 'index'])->name('cash.index');
                Route::get('cash/couriers/{courier}', [CashController::class, 'collections'])->whereNumber('courier')->name('cash.collections');
                Route::post('cash/couriers/{courier}/remittances', [CashController::class, 'remit'])->whereNumber('courier')->name('cash.remit');
                Route::post('cash/declarations/{declaration}/confirm', [CashController::class, 'confirmDeclaration'])->whereNumber('declaration')->name('cash.declarations.confirm');
                Route::post('cash/declarations/{declaration}/reject', [CashController::class, 'rejectDeclaration'])->whereNumber('declaration')->name('cash.declarations.reject');
                Route::get('cash/declarations/{declaration}/proof', [CashController::class, 'declarationProof'])->whereNumber('declaration')->name('cash.declarations.proof');
            });

            // ── Application livreur (/livreur) ──
            Route::middleware('courier')->prefix('courier')->name('courier.')->group(function () {
                Route::get('me', [CourierAppController::class, 'me'])->name('me');
                Route::patch('availability', [CourierAppController::class, 'availability'])->name('availability');
                Route::get('missions', [CourierAppController::class, 'missions'])->name('missions');
                Route::get('missions/{shipment}', [CourierAppController::class, 'show'])->whereNumber('shipment')->name('missions.show');
                Route::post('missions/{shipment}/door-payment', [CourierAppController::class, 'doorPayment'])->whereNumber('shipment')->middleware('throttle:20,1')->name('missions.door-payment');
                Route::post('missions/{shipment}/wave-payment', [CourierAppController::class, 'waveQr'])->whereNumber('shipment')->middleware('throttle:20,1')->name('missions.wave');
                Route::post('missions/{shipment}/wave-payment/declare', [CourierAppController::class, 'waveDeclare'])->whereNumber('shipment')->middleware('throttle:20,1')->name('missions.wave.declare');
                Route::delete('missions/{shipment}/wave-payment', [CourierAppController::class, 'waveWithdraw'])->whereNumber('shipment')->name('missions.wave.withdraw');
                Route::post('missions/{shipment}/position', [CourierAppController::class, 'savePosition'])->whereNumber('shipment')->middleware('throttle:20,1')->name('missions.position');
                Route::post('missions/{shipment}/accept', [CourierAppController::class, 'accept'])->whereNumber('shipment')->name('missions.accept');
                Route::post('missions/{shipment}/decline', [CourierAppController::class, 'decline'])->whereNumber('shipment')->middleware('throttle:20,1')->name('missions.decline');
                Route::post('missions/{shipment}/steps', [CourierAppController::class, 'step'])->whereNumber('shipment')->middleware('throttle:60,1')->name('missions.step');
                Route::put('route', [CourierAppController::class, 'route'])->name('route');
                Route::post('location', [CourierAppController::class, 'location'])->middleware('throttle:30,1')->name('location');
                Route::get('cash', [CourierAppController::class, 'cash'])->name('cash');
                Route::post('remittances', [CourierAppController::class, 'declareRemittance'])->middleware('throttle:10,1')->name('remittances.declare');
                Route::get('earnings', [CourierAppController::class, 'earnings'])->name('earnings');
            });

            // ── Boutique en ligne ──
            Route::middleware('permission:'.Permission::StoreManage->value)->group(function () {
                Route::get('online-store', [OnlineStoreController::class, 'show'])->name('online-store.show');
                Route::patch('online-store', [OnlineStoreController::class, 'update'])->name('online-store.update');
                Route::put('online-store/theme', [OnlineStoreController::class, 'updateTheme'])->name('online-store.theme');
                Route::post('online-store/theme/activate', [OnlineStoreController::class, 'activateTheme'])->name('online-store.theme.activate');
                Route::post('online-store/theme/hero-image', [OnlineStoreController::class, 'heroImage'])->name('online-store.hero.store');
                Route::delete('online-store/theme/hero-image', [OnlineStoreController::class, 'removeHeroImage'])->name('online-store.hero.destroy');
                Route::post('online-store/logo', [OnlineStoreController::class, 'logo'])->name('online-store.logo.store');
                Route::delete('online-store/logo', [OnlineStoreController::class, 'removeLogo'])->name('online-store.logo.destroy');
                Route::post('online-store/preview', [OnlineStoreController::class, 'preview'])->name('online-store.preview');
                Route::get('pages', [StorePageController::class, 'index'])->name('pages.index');
                Route::post('pages', [StorePageController::class, 'store'])->name('pages.store');
                Route::put('pages/{page}', [StorePageController::class, 'update'])->whereNumber('page')->name('pages.update');
                Route::delete('pages/{page}', [StorePageController::class, 'destroy'])->whereNumber('page')->name('pages.destroy');
                Route::get('menus', [MenuController::class, 'index'])->name('menus.index');
                Route::put('menus/{handle}', [MenuController::class, 'update'])->name('menus.update');
                Route::delete('menus/{handle}', [MenuController::class, 'destroy'])->name('menus.destroy');
            });

            // ── Zones de livraison ──
            Route::middleware('permission:'.Permission::StoreManage->value)->group(function () {
                Route::get('delivery-calendar', [DeliveryController::class, 'calendar'])->name('delivery-calendar.show');
                Route::put('delivery-calendar', [DeliveryController::class, 'updateCalendar'])->name('delivery-calendar.update');
                Route::get('alert-settings', [AlertSettingsController::class, 'show'])->name('alert-settings.show');
                Route::put('alert-settings', [AlertSettingsController::class, 'update'])->name('alert-settings.update');
                Route::post('delivery-zones', [DeliveryController::class, 'storeZone'])->name('zones.store');
                Route::put('delivery-zones/{zone}', [DeliveryController::class, 'updateZone'])->whereNumber('zone')->name('zones.update');
                Route::delete('delivery-zones/{zone}', [DeliveryController::class, 'destroyZone'])->whereNumber('zone')->name('zones.destroy');
                Route::put('delivery-rates', [DeliveryRatesController::class, 'update'])->name('delivery-rates.update');
                Route::post('delivery-rates/checked', [DeliveryRatesController::class, 'confirm'])->name('delivery-rates.checked');
                Route::delete('delivery-rates/places/{place}', [DeliveryRatesController::class, 'forget'])->whereNumber('place')->name('delivery-rates.forget');
            });

            // ── Catalogue ──
            Route::middleware('permission:'.Permission::ProductsView->value)->group(function () {
                Route::get('products', [ProductController::class, 'index'])->name('products.index');
                Route::get('products/{product}', [ProductController::class, 'show'])->whereNumber('product')->name('products.show');
                Route::get('products/{product}/stores', [ProductController::class, 'stores'])->whereNumber('product')->name('products.stores');
                Route::get('collections', [CollectionController::class, 'index'])->name('collections.index');
                Route::get('collections/{collection}', [CollectionController::class, 'show'])->whereNumber('collection')->name('collections.show');
                Route::get('tags', [TagController::class, 'index'])->name('tags.index');
                Route::get('packs', [PackController::class, 'index'])->name('packs.index');
                Route::get('packs/{product}', [PackController::class, 'show'])->whereNumber('product')->name('packs.show');
            });
            Route::middleware('permission:'.Permission::ProductsManage->value)->group(function () {
                Route::post('products', [ProductController::class, 'store'])->name('products.store');
                Route::post('products/draft', [ProductController::class, 'draft'])->middleware('throttle:20,1')->name('products.draft');
                Route::put('products/{product}', [ProductController::class, 'update'])->whereNumber('product')->name('products.update');
                Route::post('products/{product}/duplicate', [ProductController::class, 'duplicate'])->whereNumber('product')->name('products.duplicate');
                Route::post('products/{product}/copy', [ProductController::class, 'copy'])->whereNumber('product')->name('products.copy');
                Route::delete('products/{product}', [ProductController::class, 'destroy'])->whereNumber('product')->name('products.destroy');
                Route::get('products/{product}/bundle', [BundleController::class, 'show'])->whereNumber('product')->name('products.bundle.show');
                Route::put('products/{product}/bundle', [BundleController::class, 'update'])->whereNumber('product')->name('products.bundle.update');
                Route::post('packs', [PackController::class, 'store'])->name('packs.store');
                Route::put('packs/{product}', [PackController::class, 'update'])->whereNumber('product')->name('packs.update');
                Route::post('pack-offers', [PackController::class, 'storeOffer'])->name('pack-offers.store');
                Route::put('pack-offers/{offer}', [PackController::class, 'updateOffer'])->whereNumber('offer')->name('pack-offers.update');
                Route::delete('pack-offers/{offer}', [PackController::class, 'destroyOffer'])->whereNumber('offer')->name('pack-offers.destroy');
                Route::post('products/{product}/images', [ProductImageController::class, 'store'])->whereNumber('product')->name('products.images.store');
                Route::put('products/{product}/images/order', [ProductImageController::class, 'reorder'])->whereNumber('product')->name('products.images.order');
                Route::delete('products/{product}/images/{image}', [ProductImageController::class, 'destroy'])->whereNumber(['product', 'image'])->name('products.images.destroy');

                Route::post('collections', [CollectionController::class, 'store'])->name('collections.store');
                Route::put('collections/{collection}', [CollectionController::class, 'update'])->whereNumber('collection')->name('collections.update');
                Route::delete('collections/{collection}', [CollectionController::class, 'destroy'])->whereNumber('collection')->name('collections.destroy');

                Route::get('catalog/export', [CatalogTransferController::class, 'export'])->name('catalog.export');
                Route::post('catalog/import', [CatalogTransferController::class, 'import'])->middleware('throttle:20,1')->name('catalog.import');
                Route::post('catalog/import/delivery-app/preview', [CatalogTransferController::class, 'deliveryAppPreview'])->middleware('throttle:10,1')->name('catalog.delivery-app.preview');
                Route::post('catalog/import/delivery-app', [CatalogTransferController::class, 'deliveryAppImport'])->middleware('throttle:10,1')->name('catalog.delivery-app.import');
            });

            // ── Stock ──
            Route::middleware('permission:'.Permission::StockManage->value)->prefix('stock')->name('stock.')->group(function () {
                Route::get('summary', [LevelController::class, 'summary'])->name('summary');
                Route::get('levels', [LevelController::class, 'index'])->name('levels');
                Route::post('adjustments', [LevelController::class, 'adjust'])->name('adjust');
                Route::get('movements', [LevelController::class, 'movements'])->name('movements');
                Route::get('variants', [LevelController::class, 'variants'])->name('variants');

                Route::get('locations', [LocationController::class, 'index'])->name('locations.index');
                Route::post('locations', [LocationController::class, 'store'])->name('locations.store');
                Route::put('locations/{location}', [LocationController::class, 'update'])->whereNumber('location')->name('locations.update');

                Route::get('receipts', [ReceiptController::class, 'index'])->name('receipts.index');
                Route::post('receipts', [ReceiptController::class, 'store'])->name('receipts.store');
                Route::get('receipts/{receipt}', [ReceiptController::class, 'show'])->whereNumber('receipt')->name('receipts.show');
                Route::get('suppliers', [PurchaseOrderController::class, 'suppliers'])->middleware('feature:suppliers')->name('suppliers');
                Route::post('suppliers', [PurchaseOrderController::class, 'storeSupplier'])->middleware('feature:suppliers')->name('suppliers.store');
                Route::put('suppliers/{supplier}', [PurchaseOrderController::class, 'updateSupplier'])->whereNumber('supplier')->middleware('feature:suppliers')->name('suppliers.update');
                Route::get('purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('feature:suppliers')->name('purchase-orders.index');
                Route::get('purchase-orders/suggestions', [PurchaseOrderController::class, 'suggestions'])->middleware('feature:suppliers')->name('purchase-orders.suggestions');
                Route::post('purchase-orders', [PurchaseOrderController::class, 'store'])->middleware('feature:suppliers')->name('purchase-orders.store');
                Route::get('purchase-orders/{order}', [PurchaseOrderController::class, 'show'])->whereNumber('order')->middleware('feature:suppliers')->name('purchase-orders.show');
                Route::put('purchase-orders/{order}', [PurchaseOrderController::class, 'update'])->whereNumber('order')->middleware('feature:suppliers')->name('purchase-orders.update');
                Route::post('purchase-orders/{order}/send', [PurchaseOrderController::class, 'send'])->whereNumber('order')->middleware('feature:suppliers')->name('purchase-orders.send');
                Route::post('purchase-orders/{order}/receive', [PurchaseOrderController::class, 'receive'])->whereNumber('order')->middleware('feature:suppliers')->name('purchase-orders.receive');
                Route::post('purchase-orders/{order}/pay', [PurchaseOrderController::class, 'pay'])->whereNumber('order')->middleware('feature:suppliers')->name('purchase-orders.pay');
                Route::post('purchase-orders/{order}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('order')->middleware('feature:suppliers')->name('purchase-orders.cancel');

                Route::get('transfers', [TransferController::class, 'index'])->name('transfers.index');
                Route::post('transfers', [TransferController::class, 'store'])->name('transfers.store');
                Route::get('transfers/{transfer}', [TransferController::class, 'show'])->whereNumber('transfer')->name('transfers.show');
                Route::post('transfers/{transfer}/receive', [TransferController::class, 'receive'])->whereNumber('transfer')->name('transfers.receive');
                Route::post('transfers/{transfer}/cancel', [TransferController::class, 'cancel'])->whereNumber('transfer')->name('transfers.cancel');

                Route::get('store-transfers', [StoreTransferController::class, 'index'])->name('store-transfers.index');
                Route::post('store-transfers', [StoreTransferController::class, 'store'])->name('store-transfers.store');

                Route::get('counts', [CountController::class, 'index'])->name('counts.index');
                Route::post('counts', [CountController::class, 'store'])->name('counts.store');
                Route::get('counts/{count}', [CountController::class, 'show'])->whereNumber('count')->name('counts.show');
                Route::put('counts/{count}/items', [CountController::class, 'saveItems'])->whereNumber('count')->name('counts.items');
                Route::post('counts/{count}/complete', [CountController::class, 'complete'])->whereNumber('count')->name('counts.complete');
                Route::post('counts/{count}/cancel', [CountController::class, 'cancel'])->whereNumber('count')->name('counts.cancel');
            });
        });
    });
});
