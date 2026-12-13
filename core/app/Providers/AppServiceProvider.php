<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\View;
use App\BasicSetting as BS;
use App\BasicExtended as BE;
use App\Social;
use App\Ulink;
use App\Page;
use App\Scategory;
use App\Language;
use App\Menu;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // The customer cannot register or configure this executor. Both the global
        // gate and the private per-tenant release-evidence checks must pass.
        if (config('booking_internal.public_commit_enabled', false) !== true) {
            return;
        }
        $profiles = config('booking_internal.public_commit_tenants', []);
        if (!is_array($profiles) || !$profiles) {
            return;
        }
        $this->app->singleton(\App\Booking\Public\Checkout\CheckoutSubmissionExecutor::class,
            static function () use ($profiles) {
                return new \App\Booking\Public\Checkout\NativeCheckoutSubmissionExecutor(
                    $profiles, dirname(base_path()) . '/private/booking-sidecar'
                );
            });
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Installation routing belongs in HTTP middleware. Terminating here also
        // aborts Artisan commands, including fresh-install feature migrations.

        // Shared view data for every PlusAgency theme and the admin panel. The
        // imported source kept these model imports but lost the composer, so
        // every layout that reads $bs, $be or $bex failed (Scheduled #76).
        // Nothing runs for Artisan, and nothing runs before installation.
        if ($this->app->runningInConsole() || ! is_file(storage_path('installed'))) {
            return;
        }
        \Illuminate\Pagination\Paginator::useBootstrap();

        View::composer('*', function ($view): void {
            // Load once per request, not once per rendered partial.
            $attributes = request()->attributes;
            if (! $attributes->has('titan.shared_view_data')) {
                $attributes->set('titan.shared_view_data', self::sharedViewData());
            }
            $shared = $attributes->get('titan.shared_view_data');
            foreach ($shared as $key => $value) {
                // Never overwrite data a controller passed explicitly.
                if (! array_key_exists($key, $view->getData())) {
                    $view->with($key, $value);
                }
            }
        });
    }

    /** @return array<string,mixed> */
    private static function sharedViewData(): array
    {
        $currentLang = null;
        if (session()->has('lang')) {
            $currentLang = Language::where('code', session()->get('lang'))->first();
        }
        if (! $currentLang) {
            $currentLang = Language::where('is_default', 1)->first() ?? Language::orderBy('id')->first();
        }
        if (! $currentLang) {
            // No language seeded: let the views fail visibly rather than guess.
            return ['langs' => collect(), 'socials' => collect(), 'rtl' => 0];
        }

        $menu = Menu::where('language_id', $currentLang->id)->first();

        return [
            'currentLang' => $currentLang,
            'bs' => $currentLang->basic_setting,
            'be' => $currentLang->basic_extended,
            'bex' => $currentLang->basic_extra,
            'menus' => $menu ? $menu->menus : json_encode([]),
            'rtl' => (int) $currentLang->rtl === 1 ? 1 : 0,
            'langs' => Language::all(),
            'socials' => Social::orderBy('serial_number', 'ASC')->get(),
            'ulinks' => $currentLang->ulinks()->get(),
            'scats' => $currentLang->scategories()->where('status', 1)->orderBy('serial_number', 'ASC')->get(),
            'apopups' => $currentLang->popups()->where('status', 1)->orderBy('serial_number', 'ASC')->get(),
        ];
    }
}
