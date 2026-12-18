<?php

/**
 * MemberPress Editions; plan_adds (current plans only) is what a plan adds over the one below it, per the pricing page.
 *
 * @returns array<string, array{
 *     priority: int,
 *     name: string,
 *     addons: array<string>,
 *     plan_adds?: array<string>,
 *     disabled_addon_features?: array<string, array<string>>
 * }>
 */

return [
    'business'                => [
        'priority' => 10,
        'name'     => 'MemberPress Business',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
        ],
    ],
    'memberpress-basic'        => [
        'priority' => 20,
        'name'     => 'MemberPress Basic',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
        ],
    ],
    'memberpress-launch'        => [
        'priority'                => 25,
        'name'                    => 'MemberPress Launch',
        'addons'                  => [
            'memberpress-courses',
        ],
        'plan_adds'               => [],
        'disabled_addon_features' => [
            'memberpress-courses' => ['certificates', 'dripping'],
        ],
    ],
    'memberpress-plus'         => [
        'priority' => 30,
        'name'     => 'MemberPress Plus',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
        ],
    ],
    'memberpress-plus-2'       => [
        'priority' => 40,
        'name'     => 'MemberPress Plus',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
        ],
    ],
    'memberpress-growth'        => [
        'priority'  => 45,
        'name'      => 'MemberPress Growth',
        'addons'    => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-coachkit',
        ],
        'plan_adds' => [
            '0% Transaction Fees',
            'Community Forums (ClubCircles™)',
            'Member Directory & Profiles (ClubDirectory™)',
            'Complete CoachKit™ Platform Included',
            'Unlimited Course Quizzes',
            'Unlimited Assignments',
            'Course Completion Certificates',
            'Content Dripping',
            'Accept PayPal, Square & Manual Payments',
            'Advanced Marketing Suite',
            'Page Builder Integrations',
            'Priority #1 Top-Rated Support',
        ],
    ],
    'developer'               => [
        'priority' => 50,
        'name'     => 'MemberPress Developer',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
            'memberpress-corporate',
        ],
    ],
    'memberpress-pro'          => [
        'priority' => 60,
        'name'     => 'MemberPress Pro',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
            'memberpress-corporate',
        ],
    ],
    'memberpress-pro-5'        => [
        'priority' => 70,
        'name'     => 'MemberPress Pro',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
            'memberpress-corporate',
        ],
    ],
    'memberpress-reseller-nhw' => [
        'priority' => 70,
        'name'     => 'MemberPress Reseller',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
            'memberpress-corporate',
        ],
    ],
    'memberpress-reseller-sng' => [
        'priority' => 70,
        'name'     => 'MemberPress Reseller',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
            'memberpress-corporate',
        ],
    ],
    'memberpress-oem'          => [
        'priority' => 70,
        'name'     => 'MemberPress OEM',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
            'memberpress-corporate',
        ],
    ],
    'memberpress-elite'        => [
        'priority' => 80,
        'name'     => 'MemberPress Elite',
        'addons'   => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
            'memberpress-corporate',
            'memberpress-coachkit',
        ],
    ],
    'memberpress-scale'        => [
        'priority'  => 85,
        'name'      => 'MemberPress Scale',
        'addons'    => [
            'memberpress-courses',
            'memberpress-downloads',
            'memberpress-buddypress',
            'memberpress-developer-tools',
            'memberpress-gifting',
            'memberpress-corporate',
            'memberpress-coachkit',
        ],
        'plan_adds' => [
            'Direct Messaging (ClubConnect™)',
            'Complete Easy Affiliate™ Platform Included',
            'Developer Tools & REST API',
            'Zapier Integration',
            'Quiz & Assignment Gradebook',
            'Corporate Accounts',
            'Gifting & Gift Cards',
            'Checkout Upsells',
            'Amazon S3 Integration',
            'Accept Payments with Authorize.net',
            'File Download Management & Protection',
            'Premium #1 Top-Rated Support',
        ],
    ],
];
