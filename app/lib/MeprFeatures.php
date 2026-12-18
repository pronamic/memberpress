<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Build-level feature availability.
 *
 * MeprFeatures::active() says whether one of the plugin's own strippable
 * features ships in this build. Brand builds strip a feature (via core-cli
 * ignoreSourcePaths) either by deleting its anchor class file or by
 * replacing it with a MeprBaseStub no-op; active() mirrors the test
 * framework's isStubbed() semantics, so production gating and test gating
 * can never disagree.
 *
 * Usage: gate any UI, routing, or request-input surface that belongs to a
 * strippable feature with MeprFeatures::active('coupons'). Reads of data at
 * rest (e.g. a subscription's stored coupon) should instead use
 * MeprFeatures::class_usable() on the class they are about to touch, so
 * historical records keep rendering even while the feature's UI is stripped.
 *
 * MeprFeatures::addon_feature_enabled() answers add-ons asking, through the
 * mepr_addon_feature_enabled filter, whether one of their own features is
 * enabled. The running edition's brand data lists the add-on features it
 * leaves out.
 */
final class MeprFeatures
{
    /**
     * Map of feature keys to the anchor class whose presence defines the
     * feature. The anchor must be a file the brand strip set removes.
     *
     * @var array<string, string>
     */
    private const FEATURES = [
        'coupons' => 'MeprCouponsCtrl',
    ];

    /**
     * Whether a strippable feature is active in this build.
     *
     * @param  string $feature The feature key, e.g. 'coupons'.
     * @return boolean
     */
    public static function active($feature)
    {
        $class  = self::FEATURES[$feature] ?? '';
        $active = $class !== '' && self::class_usable($class);

        /**
         * Filters whether a strippable feature is active.
         *
         * Lets brand add-ons disable a feature without deleting files
         * (e.g. add_filter('mepr_feature_coupons_active', '__return_false')).
         * Add the filter no later than plugins_loaded priority 0 (any plugin
         * main file qualifies) so the feature module also skips registering
         * its hooks and post type; filters added later only affect surfaces
         * that consult this predicate at call time.
         *
         * @param boolean $active Whether the feature's anchor class is usable.
         */
        return (bool) MeprHooks::apply_filters("mepr_feature_{$feature}_active", $active);
    }

    /**
     * Answers whether an add-on feature is enabled in the running edition.
     *
     * Hooked to the mepr_addon_feature_enabled filter, which an add-on fires
     * with true, its plugin slug and the feature's slug before loading the
     * feature. A falsy answer from an earlier callback stands; otherwise the
     * answer is false when the edition's brand data lists the feature and
     * true when it does not.
     *
     * @param  mixed  $enabled Whether the feature is enabled so far.
     * @param  string $addon   The add-on's plugin slug, e.g. 'memberpress-courses'.
     * @param  string $feature The feature's slug, e.g. 'certificates'.
     * @return boolean
     */
    public static function addon_feature_enabled($enabled, string $addon, string $feature): bool
    {
        if (!$enabled) {
            return false;
        }

        return !self::edition_disables_addon_feature(MeprUtils::get_edition(MEPR_EDITION), $addon, $feature);
    }

    /**
     * Whether an edition's brand data lists an add-on feature as left out.
     *
     * @param  array<string,mixed>|null $edition The edition's entry in the brand's editions data,
     *                                           or null when the edition has none.
     * @param  string                   $addon   The add-on's plugin slug.
     * @param  string                   $feature The feature's slug.
     * @return boolean
     */
    public static function edition_disables_addon_feature(?array $edition, string $addon, string $feature): bool
    {
        return in_array($feature, (array) ($edition['disabled_addon_features'][$addon] ?? []), true);
    }

    /**
     * Whether a class is present and is not a brand stub.
     *
     * Mirrors tests/Framework/TestCase.php::isStubbed(): a class replaced by
     * a MeprBaseStub subclass counts as stripped, because its methods no-op
     * and must not be trusted for UI, routing, or price math.
     *
     * @param  string $class The fully qualified class name.
     * @return boolean
     */
    public static function class_usable($class)
    {
        return class_exists($class) && !is_subclass_of($class, 'MeprBaseStub', true);
    }
}
