<?php

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\AccountAccessController;
use App\Http\Controllers\QualityFormsDriveSetupController;
use App\Http\Controllers\authentications\ForgotPasswordBasic;
use App\Http\Controllers\authentications\RegisterBasic;
use App\Http\Controllers\cards\CardBasic;
use App\Http\Controllers\CesAnalyticsController;
use App\Http\Controllers\dashboard\Analytics;
use App\Http\Controllers\extended_ui\PerfectScrollbar;
use App\Http\Controllers\extended_ui\TextDivider;
use App\Http\Controllers\form_elements\BasicInput;
use App\Http\Controllers\form_elements\InputGroups;
use App\Http\Controllers\form_layouts\HorizontalForm;
use App\Http\Controllers\form_layouts\VerticalForm;
use App\Http\Controllers\icons\RiIcons;
use App\Http\Controllers\layouts\Blank;
use App\Http\Controllers\layouts\Container;
use App\Http\Controllers\layouts\Fluid;
use App\Http\Controllers\layouts\WithoutMenu;
use App\Http\Controllers\layouts\WithoutNavbar;
use App\Http\Controllers\pages\AccountSettingsAccount;
use App\Http\Controllers\pages\AccountSettingsConnections;
use App\Http\Controllers\pages\AccountSettingsNotifications;
use App\Http\Controllers\pages\MiscError;
use App\Http\Controllers\pages\MiscUnderMaintenance;
use App\Http\Controllers\PillarController;
use App\Http\Controllers\QualityFormsController;
use App\Http\Controllers\tables\Basic as TablesBasic;
use App\Http\Controllers\user_interface\Accordion;
use App\Http\Controllers\user_interface\Alerts;
use App\Http\Controllers\user_interface\Badges;
use App\Http\Controllers\user_interface\Buttons;
use App\Http\Controllers\user_interface\Carousel;
use App\Http\Controllers\user_interface\Collapse;
use App\Http\Controllers\user_interface\Dropdowns;
use App\Http\Controllers\user_interface\Footer;
use App\Http\Controllers\user_interface\ListGroups;
use App\Http\Controllers\user_interface\Modals;
use App\Http\Controllers\user_interface\Navbar;
use App\Http\Controllers\user_interface\Offcanvas;
use App\Http\Controllers\user_interface\PaginationBreadcrumbs;
use App\Http\Controllers\user_interface\Progress;
use App\Http\Controllers\user_interface\Spinners;
use App\Http\Controllers\user_interface\TabsPills;
use App\Http\Controllers\user_interface\Toasts;
use App\Http\Controllers\user_interface\TooltipsPopovers;
use App\Http\Controllers\user_interface\Typography;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// Keep the sign-in and OAuth callback accessible without authentication.
Route::get('/', function () {
    return Auth::check() ? redirect()->route('dashboard-analytics') : view('personal.login');
})->name('login');
Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback');
Route::post('/logout', [GoogleAuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware(['auth', 'qams.roles'])->group(function () {
    Route::get('/access/switch-account', [AccountAccessController::class, 'index'])->name('access.switcher');
    Route::post('/access/switch-account/{user}', [AccountAccessController::class, 'switch'])->name('access.switch');
    Route::post('/access/stop-switching', [AccountAccessController::class, 'stop'])->name('access.stop');
    Route::get('/dashboard', [Analytics::class, 'index'])->name('dashboard-analytics');
    Route::get('/dashboard/analytics-panels/{system}', [Analytics::class, 'analyticsPanel'])->name('dashboard.analytics-panel');
    Route::get('/quality-forms', [QualityFormsController::class, 'index'])->name('quality-forms');
    Route::get('/quality-forms/requests', [\App\Http\Controllers\QualityFormRequestController::class, 'index'])->name('quality-forms.requests');
    Route::post('/quality-forms/download-requests', [\App\Http\Controllers\QualityFormDownloadRequestController::class, 'store'])->name('quality-forms.download-requests.store');
    Route::patch('/quality-forms/download-requests/{qualityFormDownloadRequest}', [\App\Http\Controllers\QualityFormDownloadRequestController::class, 'updateStatus'])->name('quality-forms.download-requests.status');
    Route::get('/quality-forms/drive-setup', [QualityFormsDriveSetupController::class, 'start'])->middleware('signed')->name('quality-forms.drive-setup');
    Route::get('/quality-forms/drive-setup/callback', [QualityFormsDriveSetupController::class, 'callback'])->name('quality-forms.drive-setup.callback');
    Route::get('/quality-forms/drive-setup/folder', [QualityFormsDriveSetupController::class, 'folder'])->name('quality-forms.drive-setup.folder');
    Route::post('/quality-forms/drive-setup/approve', [QualityFormsDriveSetupController::class, 'approve'])->name('quality-forms.drive-setup.approve');
    Route::post('/quality-forms/import', [QualityFormsController::class, 'store'])->name('quality-forms.import');
    Route::get('/quality-forms/template', [QualityFormsController::class, 'template'])->name('quality-forms.template');
    Route::post('/quality-forms/template', [QualityFormsController::class, 'publishTemplate'])->name('quality-forms.template.publish');
    Route::post('/quality-forms/template/preview', [QualityFormsController::class, 'previewSharedDraft'])->name('quality-forms.template.preview');
    Route::post('/quality-forms/{document}/preview', [QualityFormsController::class, 'previewDraft'])->name('quality-forms.preview.draft');
    Route::get('/quality-forms/{document}/preview-word', [QualityFormsController::class, 'previewWord'])->name('quality-forms.preview-word');
    Route::post('/quality-forms/{document}/preview-font', [QualityFormsController::class, 'previewFont'])->name('quality-forms.preview.font');
    Route::get('/quality-forms/{document}/download', [QualityFormsController::class, 'download'])->name('quality-forms.download');
    Route::get('/quality-forms/{document}/download-word', [QualityFormsController::class, 'downloadWord'])->name('quality-forms.download-word');
    Route::delete('/quality-forms', [QualityFormsController::class, 'destroyAll'])->name('quality-forms.destroy-all');
    Route::delete('/quality-forms/{document}', [QualityFormsController::class, 'destroy'])->name('quality-forms.destroy');
    Route::patch('/quality-forms/{document}/status', [QualityFormsController::class, 'updateStatus'])->name('quality-forms.update-status');
    Route::get('/dashboard/systems/{system}', [Analytics::class, 'showSystem'])->name('qams.system');
    Route::get('/dashboard/systems/ces/analytics', CesAnalyticsController::class)
        ->middleware('throttle:60,1')
        ->name('qams.ces.analytics');
    Route::get('/api/qams/systems', [Analytics::class, 'systems'])->name('qams.systems');
    Route::post('/settings/pillar', [PillarController::class, 'update'])->name('pillar.update');

    // layout
    Route::get('/layouts/without-menu', [WithoutMenu::class, 'index'])->name('layouts-without-menu');
    Route::get('/layouts/without-navbar', [WithoutNavbar::class, 'index'])->name('layouts-without-navbar');
    Route::get('/layouts/fluid', [Fluid::class, 'index'])->name('layouts-fluid');
    Route::get('/layouts/container', [Container::class, 'index'])->name('layouts-container');
    Route::get('/layouts/blank', [Blank::class, 'index'])->name('layouts-blank');

    // pages
    Route::get('/pages/account-settings-account', [AccountSettingsAccount::class, 'index'])->name('pages-account-settings-account');
    Route::get('/pages/account-settings-notifications', [AccountSettingsNotifications::class, 'index'])->name('pages-account-settings-notifications');
    Route::get('/pages/account-settings-connections', [AccountSettingsConnections::class, 'index'])->name('pages-account-settings-connections');
    Route::get('/pages/misc-error', [MiscError::class, 'index'])->name('pages-misc-error');
    Route::get('/pages/misc-under-maintenance', [MiscUnderMaintenance::class, 'index'])->name('pages-misc-under-maintenance');

    // authentication
    Route::redirect('/auth/login-basic', '/')->name('auth-login-basic');
    Route::get('/auth/register-basic', [RegisterBasic::class, 'index'])->name('auth-register-basic');
    Route::get('/auth/forgot-password-basic', [ForgotPasswordBasic::class, 'index'])->name('auth-reset-password-basic');

    // cards
    Route::get('/cards/basic', [CardBasic::class, 'index'])->name('cards-basic');

    // User Interface
    Route::get('/ui/accordion', [Accordion::class, 'index'])->name('ui-accordion');
    Route::get('/ui/alerts', [Alerts::class, 'index'])->name('ui-alerts');
    Route::get('/ui/badges', [Badges::class, 'index'])->name('ui-badges');
    Route::get('/ui/buttons', [Buttons::class, 'index'])->name('ui-buttons');
    Route::get('/ui/carousel', [Carousel::class, 'index'])->name('ui-carousel');
    Route::get('/ui/collapse', [Collapse::class, 'index'])->name('ui-collapse');
    Route::get('/ui/dropdowns', [Dropdowns::class, 'index'])->name('ui-dropdowns');
    Route::get('/ui/footer', [Footer::class, 'index'])->name('ui-footer');
    Route::get('/ui/list-groups', [ListGroups::class, 'index'])->name('ui-list-groups');
    Route::get('/ui/modals', [Modals::class, 'index'])->name('ui-modals');
    Route::get('/ui/navbar', [Navbar::class, 'index'])->name('ui-navbar');
    Route::get('/ui/offcanvas', [Offcanvas::class, 'index'])->name('ui-offcanvas');
    Route::get('/ui/pagination-breadcrumbs', [PaginationBreadcrumbs::class, 'index'])->name('ui-pagination-breadcrumbs');
    Route::get('/ui/progress', [Progress::class, 'index'])->name('ui-progress');
    Route::get('/ui/spinners', [Spinners::class, 'index'])->name('ui-spinners');
    Route::get('/ui/tabs-pills', [TabsPills::class, 'index'])->name('ui-tabs-pills');
    Route::get('/ui/toasts', [Toasts::class, 'index'])->name('ui-toasts');
    Route::get('/ui/tooltips-popovers', [TooltipsPopovers::class, 'index'])->name('ui-tooltips-popovers');
    Route::get('/ui/typography', [Typography::class, 'index'])->name('ui-typography');

    // extended ui
    Route::get('/extended/ui-perfect-scrollbar', [PerfectScrollbar::class, 'index'])->name('extended-ui-perfect-scrollbar');
    Route::get('/extended/ui-text-divider', [TextDivider::class, 'index'])->name('extended-ui-text-divider');

    // icons
    Route::get('/icons/icons-ri', [RiIcons::class, 'index'])->name('icons-ri');

    // form elements
    Route::get('/forms/basic-inputs', [BasicInput::class, 'index'])->name('forms-basic-inputs');
    Route::get('/forms/input-groups', [InputGroups::class, 'index'])->name('forms-input-groups');

    // form layouts
    Route::get('/form/layouts-vertical', [VerticalForm::class, 'index'])->name('form-layouts-vertical');
    Route::get('/form/layouts-horizontal', [HorizontalForm::class, 'index'])->name('form-layouts-horizontal');

    // tables
    Route::get('/tables/basic', [TablesBasic::class, 'index'])->name('tables-basic');
});
