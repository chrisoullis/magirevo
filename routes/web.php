<?php

use App\Http\Controllers\AnalyticsExportController;
use App\Http\Controllers\AnalyticsPreferenceController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ContributorRecipeStudioController;
use App\Http\Controllers\CookingAnalyticsController;
use App\Http\Controllers\CookingRecordPhotoGalleryController;
use App\Http\Controllers\CookingRecordPublishingController;
use App\Http\Controllers\CookingSessionController;
use App\Http\Controllers\EditorialAnalyticsController;
use App\Http\Controllers\EditorialArticleController;
use App\Http\Controllers\EditorialPreviewController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\IngredientController;
use App\Http\Controllers\IngredientImageController;
use App\Http\Controllers\MealPlanShareController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MyKitchenController;
use App\Http\Controllers\NewsletterCampaignPreviewController;
use App\Http\Controllers\NewsletterSubscriptionController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\RecipeCookingHistoryController;
use App\Http\Controllers\RecipeCookingRecordController;
use App\Http\Controllers\RecipeDietaryClaimReportController;
use App\Http\Controllers\RecipeRatingReplyController;
use App\Http\Controllers\RecipeRightsEvidenceController;
use App\Http\Controllers\RecipeShareAnalyticsController;
use App\Http\Controllers\RecipeVariationController;
use App\Http\Controllers\SavedRecipesController;
use App\Http\Controllers\SaveRecipeController;
use App\Http\Controllers\SharedWithMeController;
use App\Http\Controllers\SitemapController;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

Route::get('/rights-evidence/{permission}', RecipeRightsEvidenceController::class)
    ->middleware(['auth', 'verified', 'throttle:20,1'])->whereNumber('permission')->name('recipes.rights-evidence');

Route::redirect('/', '/en');
Route::get('/media/{media}', [MediaController::class, 'show'])->whereNumber('media')->name('media.show');
Route::get('/ingredient-images/{image}/{variant}/{version}', [IngredientImageController::class, 'show'])
    ->whereNumber('image')->where('variant', 'display|thumbnail')->where('version', '[a-f0-9]{32}')->name('ingredients.image');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('/share/week', [MealPlanShareController::class, 'show'])->middleware('throttle:60,1')->name('sharing.week.show');
Route::get('/share/week/content', [MealPlanShareController::class, 'content'])->middleware('throttle:60,1')->name('sharing.week.content');
Route::pattern('locale', 'en|el');

Route::prefix('{locale}')->middleware(SetLocale::class)->group(function (): void {
    Route::post('/analytics/editorial/articles/{article}/{kind}/{item}', [EditorialAnalyticsController::class, 'article'])
        ->whereNumber(['article', 'item'])->where('kind', 'recipe|tip')->middleware('throttle:30,1')->name('analytics.editorial.article');
    Route::post('/analytics/editorial/recipes/{recipe}/tips/{tip}', [EditorialAnalyticsController::class, 'tip'])
        ->whereNumber(['recipe', 'tip'])->middleware('throttle:30,1')->name('analytics.editorial.tip');

    Route::get('/newsletter/campaign-preview/{campaign}', NewsletterCampaignPreviewController::class)
        ->whereNumber('campaign')->middleware(['auth', 'verified', 'signed'])->name('newsletter.campaign-preview');

    Route::post('/newsletter', [NewsletterSubscriptionController::class, 'subscribe'])
        ->middleware('throttle:newsletter-subscribe')->name('newsletter.subscribe');
    Route::prefix('newsletter')->where(['token' => '[a-f0-9]{64}'])->middleware('throttle:20,1')->group(function (): void {
        Route::get('/confirm/{token}', [NewsletterSubscriptionController::class, 'confirmForm'])->name('newsletter.confirm');
        Route::post('/confirm/{token}', [NewsletterSubscriptionController::class, 'confirm'])->name('newsletter.confirm.submit');
        Route::get('/unsubscribe/{token}', [NewsletterSubscriptionController::class, 'unsubscribeForm'])->name('newsletter.unsubscribe');
        Route::post('/unsubscribe/{token}', [NewsletterSubscriptionController::class, 'unsubscribe'])->name('newsletter.unsubscribe.submit');
        Route::post('/preferences/{token}', [NewsletterSubscriptionController::class, 'preferences'])->name('newsletter.preferences');
    });

    Route::get('/articles', [EditorialArticleController::class, 'index'])->name('articles.index');
    Route::get('/articles/{slug}', [EditorialArticleController::class, 'show'])->name('articles.show');

    Route::get('/editorial/preview/{kind}/{id}', EditorialPreviewController::class)
        ->where('kind', 'article|tip')->whereNumber('id')->middleware(['auth', 'verified', 'signed'])->name('editorial.preview');

    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login.localized');
        Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:6,1');
        Route::get('/forgot-password', [PasswordResetController::class, 'requestForm'])->name('password.request');
        Route::post('/forgot-password', [PasswordResetController::class, 'send'])->middleware('throttle:password-link')->name('password.email');
        Route::get('/reset-password/{token}', [PasswordResetController::class, 'resetForm'])
            ->where('token', '[a-f0-9]{64}')->name('password.reset');
        Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('password.update');
    });

    Route::post('/analytics/cooking', CookingAnalyticsController::class)->middleware('throttle:30,1')->name('analytics.cooking');
    Route::post('/analytics/actions', RecipeShareAnalyticsController::class)->middleware('throttle:60,1')->name('analytics.actions');
    Route::get('/analytics/export', AnalyticsExportController::class)->middleware(['auth', 'verified', 'throttle:10,1'])->name('analytics.export');
    Route::get('/analytics-preferences', [AnalyticsPreferenceController::class, 'show'])->name('analytics.preferences');
    Route::post('/analytics-preferences', [AnalyticsPreferenceController::class, 'update'])->middleware('throttle:20,1')->name('analytics.preferences.update');
    Route::get('/', HomeController::class)->name('home.localized');
    Route::get('/ingredients', [IngredientController::class, 'index'])->name('ingredients.index');
    Route::get('/ingredients/{slug}', [IngredientController::class, 'show'])->name('ingredients.show');
    Route::view('/what-can-i-cook', 'what-can-i-cook')->middleware('cache.headers:private;no_store')->name('recipes.what-can-i-cook');
    Route::get('/recipe-studio/create', [ContributorRecipeStudioController::class, 'create'])->middleware(['auth', 'verified'])->name('recipes.create');
    Route::get('/recipes/{recipe}/cooking-content', [CookingSessionController::class, 'content'])->whereNumber('recipe')->middleware('throttle:120,1')->name('cooking-sessions.content');
    Route::get('/recipes/{slug}', [RecipeController::class, 'show'])->name('recipes.show');
    Route::get('/recipes/{slug}/component', [RecipeController::class, 'component'])->name('recipes.component');
    Route::get('/recipes/{slug}/print', [RecipeController::class, 'print'])->name('recipes.print');
    Route::get('/categories/{slug}', [CategoryController::class, 'show'])->name('categories.show');

    Route::middleware(['auth', 'verified'])->group(function (): void {
        Route::middleware(['cache.headers:private;no_store', 'throttle:120,1'])->group(function (): void {
            Route::post('/recipes/{recipe}/cooking-sessions', [CookingSessionController::class, 'store'])->whereNumber('recipe')->name('cooking-sessions.store');
            Route::get('/recipes/{recipe}/cooking-session', [CookingSessionController::class, 'latest'])->whereNumber('recipe')->name('cooking-sessions.latest');
            Route::get('/cooking-sessions/{session}', [CookingSessionController::class, 'show'])->whereUuid('session')->name('cooking-sessions.show');
            Route::patch('/cooking-sessions/{session}', [CookingSessionController::class, 'update'])->whereUuid('session')->name('cooking-sessions.update');
            Route::get('/recipes/{recipe}/i-made-it', [RecipeCookingRecordController::class, 'create'])->whereNumber('recipe')->name('cooking-records.create');
            Route::post('/recipes/{recipe}/cooking-records', [RecipeCookingRecordController::class, 'store'])->whereNumber('recipe')->name('cooking-records.store');
            Route::get('/cooking-records/{record}/edit', [RecipeCookingRecordController::class, 'edit'])->whereNumber('record')->name('cooking-records.edit');
            Route::patch('/cooking-records/{record}', [RecipeCookingRecordController::class, 'update'])->whereNumber('record')->name('cooking-records.update');
            Route::delete('/cooking-records/{record}', [RecipeCookingRecordController::class, 'destroy'])->whereNumber('record')->name('cooking-records.destroy');
            Route::get('/cooking/history', [RecipeCookingHistoryController::class, 'index'])->name('cooking-history.index');
            Route::get('/cooking/history/{record}', [RecipeCookingHistoryController::class, 'show'])->whereNumber('record')->name('cooking-history.show');
            Route::get('/cooking/history/{record}/edit', [RecipeCookingHistoryController::class, 'edit'])->whereNumber('record')->name('cooking-history.edit');
            Route::patch('/cooking/history/{record}', [RecipeCookingHistoryController::class, 'update'])->whereNumber('record')->name('cooking-history.update');
            Route::delete('/cooking/history/{record}', [RecipeCookingHistoryController::class, 'destroy'])->whereNumber('record')->name('cooking-history.destroy');
            Route::post('/cooking/history/{record}/cook-again', [RecipeCookingHistoryController::class, 'cookAgain'])->whereNumber('record')->name('cooking-history.cook-again');

            // Stage 5: Review publishing and community features
            Route::get('/cooking/records/{record}/share', [CookingRecordPublishingController::class, 'create'])->whereNumber('record')->name('cooking-records.share');
            Route::post('/cooking/records/{record}/review', [CookingRecordPublishingController::class, 'storeReview'])->whereNumber('record')->name('cooking-records.review.store');
            Route::post('/cooking/records/{record}/publish-photos', [CookingRecordPublishingController::class, 'publishPhotos'])->whereNumber('record')->name('cooking-records.photos.publish');
            Route::post('/cooking/records/{record}/unpublish-photos', [CookingRecordPublishingController::class, 'unpublishPhotos'])->whereNumber('record')->name('cooking-records.photos.unpublish');

            Route::post('/recipe-ratings/{rating}/replies', [RecipeRatingReplyController::class, 'store'])->whereNumber('rating')->name('recipe-ratings.replies.store');
            Route::patch('/recipe-rating-replies/{reply}', [RecipeRatingReplyController::class, 'update'])->whereNumber('reply')->name('recipe-rating-replies.update');
            Route::delete('/recipe-rating-replies/{reply}', [RecipeRatingReplyController::class, 'destroy'])->whereNumber('reply')->name('recipe-rating-replies.destroy');
        });

        // Public routes for community photo gallery
        Route::get('/recipes/{recipe}/community-photos', [CookingRecordPhotoGalleryController::class, 'index'])->whereNumber('recipe')->name('recipes.community-photos');
        Route::get('/recipes/{recipe}/community-photos/{photoId}', [CookingRecordPhotoGalleryController::class, 'show'])->whereNumber('recipe')->name('recipes.community-photo');

        Route::get('/recipe-studio/{recipe}', [ContributorRecipeStudioController::class, 'edit'])->whereNumber('recipe')->name('recipes.studio.edit');
        Route::get('/my-kitchen', MyKitchenController::class)->name('my-kitchen.index');
        Route::get('/my-recipes', [RecipeVariationController::class, 'index'])->name('recipes.personal');
        Route::get('/my-recipes/{recipe}/edit', [RecipeVariationController::class, 'edit'])->whereNumber('recipe')->name('recipes.variations.edit');
        Route::get('/shared-with-me', SharedWithMeController::class)->name('recipes.shared');
        Route::view('/recipes/{recipe}/sharing', 'recipes.sharing')->whereNumber('recipe')->name('recipes.sharing');
        Route::view('/contributor', 'contributor.show')->name('contributor.show');
        Route::get('/saved-recipes', SavedRecipesController::class)->name('recipes.saved');
        Route::view('/planner', 'planner.show')->name('planner.index');
        Route::view('/planner/templates', 'planner.templates')->name('planner.templates');
        Route::view('/households/{household}/planner/templates', 'planner.templates')->whereNumber('household')->name('households.templates');
        Route::view('/planner/batches', 'planner.batches')->name('planner.batches');
        Route::view('/households/{household}/planner/batches', 'planner.batches')->whereNumber('household')->name('households.batches');
        Route::view('/planner/shopping', 'planner.shopping')->name('planner.shopping');
        Route::view('/households/{household}/planner/shopping', 'planner.shopping')->whereNumber('household')->name('households.shopping');
        Route::view('/households/{household}/planner', 'planner.show')->whereNumber('household')->name('households.planner');
        Route::view('/households', 'households.index')->name('households.index');
        Route::view('/households/invitations/{token}', 'households.invitation')->middleware('throttle:20,1')->name('households.invitations.show');
        Route::view('/households/{household}', 'households.show')->whereNumber('household')->name('households.show');
        Route::post('/recipes/{recipe}/save', SaveRecipeController::class)->name('recipes.save');
        Route::post('/recipes/{slug}/dietary-claims/{claim}/report', [RecipeDietaryClaimReportController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('recipes.dietary-claims.report');
    });
});

Route::middleware('guest')->group(function () {
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])->middleware('throttle:6,1');
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:6,1');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/email/verify', EmailVerificationPromptController::class)->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')->name('verification.send');
});
