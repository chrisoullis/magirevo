<?php

namespace App\Support;

/** Event names are server-owned. No arbitrary properties or client event names are stored. */
final class AnalyticsVocabulary
{
    public const SHARES = [
        'recipe_share_opened', 'recipe_share_intent', 'recipe_share_copy_success',
        'recipe_native_share_started', 'recipe_native_share_resolved', 'recipe_native_share_cancelled',
        'recipe_share_internal_created', 'recipe_share_internal_revoked',
        'weekly_plan_share_link_created', 'weekly_plan_share_link_revoked',
        'weekly_plan_share_link_opened_authorized', 'weekly_plan_share_email_requested',
        'weekly_plan_share_email_sent', 'household_plan_share_access_granted',
    ];

    public const NEWSLETTER_OPERATIONAL = [
        'newsletter_subscription_requested', 'newsletter_subscription_confirmed', 'newsletter_unsubscribed',
        'newsletter_campaign_sent', 'newsletter_delivery_submitted', 'newsletter_delivery_failed',
        'newsletter_delivery_skipped', 'newsletter_delivery_uncertain',
    ];

    public const EDITORIAL = ['article_view', 'article_recipe_click', 'article_related_tip_click', 'recipe_tip_expand'];

    public const OPERATIONAL = [
        ...self::NEWSLETTER_OPERATIONAL,
        'recipe_share_internal_created', 'recipe_share_internal_revoked',
        'weekly_plan_share_link_created', 'weekly_plan_share_link_revoked',
        'weekly_plan_share_link_opened_authorized', 'weekly_plan_share_email_requested',
        'weekly_plan_share_email_sent', 'household_plan_share_access_granted',
    ];

    public const PRODUCT = [
        ...self::EDITORIAL, ...self::NEWSLETTER_OPERATIONAL,
        'recipe_view', 'search_performed', 'search_zero_results', 'search_result_clicked', 'search_filter_used',
        'favorite_added', 'favorite_removed', 'cooking_started', 'cooking_completed', 'cooking_abandoned',
        'cooking_resumed', 'cooking_progress', 'cooking_timer_used',
        'cooking_record_created', 'cooking_record_updated', 'cooking_record_deleted',
        'shopping_generated', 'shopping_regenerated', 'shopping_recipe_added',
        'plan_created', 'plan_recipe_added', 'plan_reused',
        'cook_query', 'cook_zero_results', 'cook_result_selected',
        'ingredient_view', 'ingredient_search', 'ingredient_search_zero_results',
        'variation_created', 'variation_submitted', 'variation_published',
        'recommendation_clicked',
    ];

    public const ACTIONS = ['recipe_share_intent', 'recipe_share_copy_success', 'recipe_native_share_resolved'];

    public const METHODS = ['', 'native', 'whatsapp', 'facebook', 'pinterest', 'email', 'copy_link', 'internal', 'share_link', 'household'];

    public static function valid(string $code): bool
    {
        return in_array($code, [...self::SHARES, ...self::PRODUCT], true);
    }
}
