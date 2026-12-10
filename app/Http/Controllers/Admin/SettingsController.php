<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Support\Activity;
use App\Support\CurrentStore;
use App\Support\Local;
use App\Support\StoreExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $settings = $this->currentSettings($request);
        $subscription = Subscription::current();

        return Inertia::render('Admin/Settings/Index', [
            'settings' => $this->transform($settings),
            // Not 'notifications': that name is the bell's shared prop.
            'alertSettings' => [
                'notify_low_stock' => $settings->notify_low_stock,
                'notify_daily_sales_email' => $settings->notify_daily_sales_email,
                'reminder_email' => $subscription?->reminder_email ?? true,
                'reminder_sms' => $subscription?->reminder_sms ?? false,
            ],
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'store_name' => ['required', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:150'],
            'business_hours' => ['required', 'array'],
            'business_hours.*.day' => ['required', 'string'],
            'business_hours.*.open' => ['nullable', 'string'],
            'business_hours.*.close' => ['nullable', 'string'],
            'business_hours.*.closed' => ['required', 'boolean'],
            'logo' => ['nullable', 'image', 'max:2048'],
        ]);

        $settings = $this->currentSettings($request);

        if ($request->hasFile('logo')) {
            if ($settings->logo_path) {
                Storage::disk('public')->delete($settings->logo_path);
            }
            $validated['logo_path'] = $request->file('logo')->store('store-logos', 'public');
        }
        unset($validated['logo']);

        // forceFormData (needed for the logo upload) serializes booleans as
        // the strings "0"/"1", which are both truthy in JS — normalize
        // before persisting so the checkbox state round-trips correctly.
        $validated['business_hours'] = collect($validated['business_hours'])
            ->map(fn ($day) => [...$day, 'closed' => filter_var($day['closed'], FILTER_VALIDATE_BOOLEAN)])
            ->all();

        $settings->update($validated);
        // The store's name shows across the app, so keep it in step with the profile.
        CurrentStore::store()?->update(['name' => $validated['store_name']]);
        Activity::log('settings.update', 'Updated the store profile');

        return back()->with('status', 'profile-updated');
    }

    public function updateReceipt(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'receipt_logo_enabled' => ['required', 'boolean'],
            'receipt_header' => ['nullable', 'string', 'max:255'],
            'receipt_footer' => ['nullable', 'string', 'max:1000'],
            'receipt_paper' => ['nullable', 'in:58,80'],
            'receipt_locale' => ['sometimes', 'in:en,bn'],
            'receipt_bangla_digits' => ['sometimes', 'boolean'],
        ]);

        $this->currentSettings($request)->update($validated);

        Activity::log('settings.update', 'Updated receipt settings');

        return back()->with('status', 'receipt-updated');
    }

    public function updateTax(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'tax_inclusive' => ['required', 'boolean'],
            'tax_classes' => ['required', 'array', 'min:1'],
            'tax_classes.*.name' => ['required', 'string'],
            'tax_classes.*.label' => ['required', 'string', 'max:60'],
            'tax_classes.*.rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $this->currentSettings($request)->update($validated);

        Activity::log('settings.update', 'Updated tax settings');

        return back()->with('status', 'tax-updated');
    }

    public function updateLoyalty(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'loyalty_enabled' => ['required', 'boolean'],
            'loyalty_spend_per_point' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'loyalty_point_value' => ['required', 'numeric', 'min:0.01', 'max:10000'],
        ]);

        $this->currentSettings($request)->update($validated);

        Activity::log('settings.update', 'Updated loyalty settings');

        return back()->with('status', __('Loyalty settings saved.'));
    }

    public function updateLocalization(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'currency_symbol' => ['required', 'string', 'max:5'],
            'currency_code' => ['required', 'string', 'size:3', 'alpha'],
            'date_format' => ['required', Rule::in(Local::DATE_FORMATS)],
            'timezone' => ['required', 'timezone:all'],
        ]);

        $validated['currency_code'] = strtoupper($validated['currency_code']);
        $this->currentSettings($request)->update($validated);

        Activity::log('settings.update', 'Updated currency and localization');

        return back()->with('status', 'localization-updated');
    }

    public function updateNotifications(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'notify_low_stock' => ['required', 'boolean'],
            'notify_daily_sales_email' => ['required', 'boolean'],
            'reminder_email' => ['required', 'boolean'],
        ]);

        $this->currentSettings($request)->update([
            'notify_low_stock' => $validated['notify_low_stock'],
            'notify_daily_sales_email' => $validated['notify_daily_sales_email'],
        ]);

        Subscription::current()->update([
            'reminder_email' => $validated['reminder_email'],
            // Nothing sends SMS yet, so it stays off whatever is posted.
            'reminder_sms' => false,
        ]);

        return back()->with('status', 'notifications-updated');
    }

    /** Every table of the store as CSV files in one ZIP (B43). */
    public function exportData(Request $request): BinaryFileResponse
    {
        $settings = $this->currentSettings($request);
        $path = StoreExport::build($settings->store_name);

        $settings->forceFill(['last_exported_at' => now()])->save();
        Activity::log('settings.export', 'Downloaded a full data export');

        $name = Str::slug($settings->store_name).'-data-'.Local::today()->toDateString().'.zip';

        return response()->download($path, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    private function currentSettings(Request $request): StoreSetting
    {
        return StoreSetting::firstOrCreate(
            [],
            [
                'store_name' => CurrentStore::store()?->name ?? $request->user()->name."'s Store",
                'business_hours' => $this->defaultBusinessHours(),
                'tax_classes' => $this->defaultTaxClasses(),
            ],
        );
    }

    private function defaultBusinessHours(): array
    {
        return collect(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'])
            ->map(fn ($day) => ['day' => $day, 'open' => '09:00', 'close' => '21:00', 'closed' => false])
            ->all();
    }

    private function defaultTaxClasses(): array
    {
        return [
            ['name' => 'standard', 'label' => 'Standard', 'rate' => 5],
            ['name' => 'reduced', 'label' => 'Reduced', 'rate' => 2.5],
            ['name' => 'zero', 'label' => 'Zero-rated', 'rate' => 0],
        ];
    }

    private function transform(StoreSetting $s): array
    {
        return [
            'store_name' => $s->store_name,
            'logo_url' => $s->logo_path ? Storage::disk('public')->url($s->logo_path) : null,
            'address' => $s->address,
            'phone' => $s->phone,
            'email' => $s->email,
            'business_hours' => $s->business_hours ?? $this->defaultBusinessHours(),
            'receipt_logo_enabled' => $s->receipt_logo_enabled,
            'receipt_header' => $s->receipt_header,
            'receipt_footer' => $s->receipt_footer,
            'receipt_paper' => $s->receipt_paper ?: '80',
            'receipt_locale' => $s->receipt_locale ?: 'en',
            'receipt_bangla_digits' => (bool) $s->receipt_bangla_digits,
            'loyalty_enabled' => (bool) ($s->loyalty_enabled ?? true),
            'loyalty_spend_per_point' => (float) ($s->loyalty_spend_per_point ?? 100),
            'loyalty_point_value' => (float) ($s->loyalty_point_value ?? 1),
            'tax_inclusive' => $s->tax_inclusive,
            'tax_classes' => $s->tax_classes ?? $this->defaultTaxClasses(),
            'currency_symbol' => $s->currency_symbol,
            'currency_code' => $s->currency_code,
            'date_format' => $s->date_format,
            'timezone' => $s->timezone,
            'last_exported_at' => Local::dateTime($s->last_exported_at),
        ];
    }
}
