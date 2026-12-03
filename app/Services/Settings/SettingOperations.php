<?php

namespace App\Services\Settings;

use App\Exceptions\RevisionConflict;
use App\Http\Controllers\Admin\Concerns\PersistsSettings;
use App\Models\Locale;
use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use App\Providers\ShopServiceProvider;
use App\Services\Editorial\EditorialActor;
use App\Services\Mail\MailSettings;
use App\Services\Revisions\ContentRevisionLedger;
use App\Services\Shop\CheckoutReadiness;
use App\Services\Shop\ShopModuleOperations;
use App\Services\SupportAccess\SupportSensitiveActions;
use App\Support\AdminLoginPath;
use App\Support\SettingDefaults;
use App\Support\ShopModule;
use App\Support\SiteTime;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Shared typed persistence; MCP additionally enforces the reviewed public settings allowlist. */
final class SettingOperations
{
    use PersistsSettings;

    /** Timestamps are excluded: rewriting an unchanged value must not invalidate other clients' reads. */
    public function fingerprint(Setting $setting): string
    {
        $attributes = array_diff_key($setting->attributesToArray(), array_flip(['created_at', 'updated_at']));
        $translations = $setting->translations()->orderBy('locale')->get(['locale', 'value'])->toArray();

        return hash('sha256', json_encode([$attributes, $translations], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function persist(User $actor, array $settings): void
    {
        abort_unless($actor->isAdmin(), 403);
        // In support mode a change to the email settings, whatever screen or tool saves it, goes to the client notice and
        // to RügerTek BEFORE it is saved, while the settings in use are still the client's (SupportSensitiveActions).
        // Setting names only, never a value.
        $mail = $this->mailChanges($settings);
        if ($mail !== []) {
            app(SupportSensitiveActions::class)->report(SupportSensitiveActions::MAIL_CHANGED, ['fields' => $mail]);
        }
        EditorialActor::run($actor, fn () => app(ContentRevisionLedger::class)->transaction(function () use ($actor, $settings) {
            foreach ($settings as $key => $value) {
                $existing = Setting::where('key', $key)->first();

                if (! $existing) {
                    continue;
                }

                // The shop switch has its own rules (config limit, delivered modes) and re-syncs the registries.
                if ($key === ShopModule::SETTING) {
                    app(ShopModuleOperations::class)->setMode($actor, (string) $value);

                    continue;
                }

                if ($existing->type === 'password' && ($value === null || $value === '')) {
                    continue;
                }

                $value = match ($existing->type) {
                    'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
                    'social_links' => $this->normalizeSocialLinks($value),
                    'map_point' => $this->normalizeMapPoint($value),
                    'rich_text' => $this->normalizeRichText($value),
                    default => $value,
                };

                Setting::set($key, $value);
            }

            Setting::clearCache();
        }, 3));
    }

    /**
     * The email settings (MailSettings::SETTING_KEYS) this save really changes, by the rules of persist(): a setting
     * without its row is not saved, an empty secret keeps the stored one and booleans compare as booleans.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private function mailChanges(array $settings): array
    {
        $input = array_intersect_key($settings, array_flip(MailSettings::SETTING_KEYS));
        if ($input === []) {
            return [];
        }
        $existing = Setting::query()->whereIn('key', array_keys($input))->pluck('key')->all();
        $changed = [];
        foreach ($input as $key => $value) {
            if (! in_array($key, $existing, true)) {
                continue;
            }
            $stored = Setting::get($key);
            $differs = match (true) {
                in_array($key, MailSettings::SECRET_KEYS, true) => is_string($value) && $value !== '' && ! hash_equals((string) $stored, $value),
                $key === 'mail_enabled' => filter_var($value, FILTER_VALIDATE_BOOLEAN) !== filter_var($stored, FILTER_VALIDATE_BOOLEAN),
                default => trim((string) $value) !== trim((string) $stored),
            };
            if ($differs) {
                $changed[] = $key;
            }
        }

        return $changed;
    }

    /**
     * Restore settings to their starter value (SettingDefaults). Without a locale the value and every localized
     * override are reset; with a non-base locale only that override is removed, so it falls back to the base value.
     * Limited to the MCP writable allowlist, like update().
     */
    public function reset(User $actor, array $keys, ?string $locale = null, array $revisions = []): void
    {
        abort_unless($actor->isAdmin(), 403);
        Validator::make(['locale' => $locale, 'keys' => $keys], ['locale' => ['nullable', Rule::in(Locale::installedCodes())], 'keys' => ['required', 'array', 'max:50'], 'keys.*' => ['string', 'distinct']])->validate();
        foreach ($keys as $key) {
            abort_unless(in_array($key, config('cms.mcp.settings_writable_keys', []), true), 422, 'Setting key is read-only in MCP.');
            abort_unless(SettingDefaults::for($key) !== null, 404, 'Setting not found.');
            abort_if($key === 'homepage_translation_group_id', 422, 'The homepage has no starter value; choose another page with settings_update.');
        }
        try {
            EditorialActor::run($actor, fn () => app(ContentRevisionLedger::class)->transaction(function () use ($keys, $locale, $revisions) {
                foreach ($keys as $key) {
                    $setting = Setting::where('key', $key)->lockForUpdate()->first();
                    abort_unless($setting, 404, 'Setting not found.');
                    if (isset($revisions[$key]) && ! hash_equals($current = $this->fingerprint($setting), $revisions[$key])) {
                        throw new RevisionConflict($revisions[$key], $current);
                    }
                    if ($locale !== null && $locale !== Locale::baseCode()) {
                        $setting->translations()->where('locale', $locale)->delete();

                        continue;
                    }
                    $setting->translations()->delete();
                    $setting->update(['value' => SettingDefaults::for($key)['value']]);
                }
            }, 3));
        } finally {
            Setting::clearCache();
            if (in_array(ShopModule::SETTING, $keys, true)) {
                ShopServiceProvider::syncRegistries();
            }
        }
    }

    public function update(User $actor, array $settings, ?string $locale = null, array $revisions = []): void
    {
        abort_unless($actor->isAdmin(), 403);
        Validator::make(['locale' => $locale, 'settings' => $settings], ['locale' => ['nullable', Rule::in(Locale::installedCodes())], 'settings' => ['required', 'array', 'max:50']])->validate();
        foreach (array_keys($settings) as $key) {
            abort_unless(in_array($key, config('cms.mcp.settings_writable_keys', []), true), 422, 'Setting key is read-only in MCP.');
        }
        Validator::make(['settings' => $settings], $this->contactSettingRules() + $this->headerSettingRules() + $this->footerSettingRules() + [
            // Same choice as the panel: a translation group whose base-language page is published.
            'settings.homepage_translation_group_id' => ['sometimes', 'string', Rule::exists('pages', 'translation_group_id')->where('locale', Locale::baseCode())->where('status', 'published')],
            'settings.site_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'settings.site_timezone' => ['sometimes', 'required', 'string', Rule::in(array_keys(SiteTime::options()))],
            'settings.site_description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'settings.site_logo' => ['sometimes', 'nullable', 'integer', 'exists:media,id'],
            'settings.site_favicon' => ['sometimes', 'nullable', 'integer', 'exists:media,id'],
            'settings.default_social_image' => ['sometimes', 'nullable', 'integer', 'exists:media,id'],
            // The config limit and delivered modes are checked by ShopModuleOperations::setMode().
            'settings.shop_mode' => ['sometimes', 'string', Rule::in(ShopModule::MODES)],
            // Order notices (empty = contact_email), the same rule as Admin > Payments and shipping.
            'settings.shop_orders_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'settings.admin_login_path' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/', function ($attribute, $value, $fail) {
                $raw = strtolower(trim((string) $value));
                $normalized = AdminLoginPath::normalize($raw);
                if ($raw !== '' && (($normalized === AdminLoginPath::DEFAULT_SEGMENT && $raw !== $normalized) || in_array($normalized, Locale::catalogCodes(), true) || Page::where('locale', Locale::baseCode())->where('slug', $normalized)->exists())) {
                    $fail(__('validation.not_in'));
                }
            }],
        ])->validate();
        if (array_key_exists('admin_login_path', $settings)) {
            $settings['admin_login_path'] = AdminLoginPath::normalize($settings['admin_login_path']);
        }
        if (array_key_exists('header_cta_url', $settings) && ! array_key_exists('header_cta_page', $settings)) {
            $settings['header_cta_page'] = null;
        }
        if (array_key_exists('header_cta_page', $settings) || array_key_exists('header_cta_url', $settings)) {
            $settings = $this->normalizeLinkDestination($settings, 'header_cta_page', 'header_cta_url');
        }
        try {
            $write = fn () => EditorialActor::run($actor, fn () => app(ContentRevisionLedger::class)->transaction(function () use ($actor, $settings, $locale, $revisions) {
                foreach ($settings as $key => $value) {
                    $setting = Setting::where('key', $key)->lockForUpdate()->first();
                    abort_unless($setting, 404, 'Setting not found.');
                    if (isset($revisions[$key])) {
                        $current = $this->fingerprint($setting);
                        if (! hash_equals($current, $revisions[$key])) {
                            throw new RevisionConflict($revisions[$key], $current);
                        }
                    }
                    if ($locale !== null && $locale !== Locale::baseCode()) {
                        abort_unless(in_array($key, ['site_name', 'site_description', 'site_logo', 'default_social_image', 'header_cta_label', 'footer_tagline', 'footer_copyright', 'footer_credit'], true), 422, 'This setting is global and does not accept localized values.');
                        $value = $setting->type === 'rich_text' ? $this->normalizeRichText($value) : $value;
                        Setting::setLocalized($key, $locale, $value);
                    } else {
                        $this->persist($actor, [$key => $value]);
                    }
                }
            }, 3));
            // The address for order notices is a requirement to sell online: a selling site keeps one (PLAN.md E3.3).
            array_intersect(array_keys($settings), ['shop_orders_email', 'contact_email']) !== []
                ? app(CheckoutReadiness::class)->guard($write, 'settings')
                : $write();
        } finally {
            Setting::clearCache();
        }
    }
}
