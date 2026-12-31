<?php

/*
 * Feature switches for modules the board has parked. Everything stays built and
 * routable; only the navigation entries disappear while a switch is off.
 */
return [
    // Monthly Tasks (duties / targets / scores / stock tracking) are planned together with the
    // L-BOX roll-out, which is delayed — keep the module idle (board 2026-10-31, common 6).
    // User 2027-01-01: on for the Duty Chart trial (January 2027) — see duty_chart_trial_until.
    'monthly_tasks' => (bool) env('MONTHLY_TASKS_ENABLED', true),

    // Duty Chart trial (New Year announcement 2027, point 10): up to and including this month
    // the task score is shown but scales NO payout (turnover salary, payroll). Empty = scores
    // always count.
    'duty_chart_trial_until' => env('DUTY_CHART_TRIAL_UNTIL', '2027-01-31'),

    // User 2026-11-11: until the branch wiring is confirmed, EVERY branch orders from Head
    // Office only — no dealer is anybody's supplier. While on: no dealer approves an order,
    // no stock ships from a dealer, the Branch form / Order Source Request / auto-map cannot
    // point a branch at another dealer. Set HQ_ONLY_SOURCING=false to bring the dealer
    // supply chain (board matrix 2026-08-26) back.
    // User 2027-01-01 (New Year announcement, point 9): the hierarchy is OPEN. Every branch still
    // starts on Head Office; a dealer becomes a supplier only through an Order Source Request
    // approved by Head Office on or after hierarchy_from (Branch::sourceApprovedByAdmin).
    'hq_only_sourcing' => (bool) env('HQ_ONLY_SOURCING', false),
    'hierarchy_from' => env('HIERARCHY_FROM', '2027-01-01'),

    // User 2026-11-14: a gold / silver item whose product carries NO making + wastage takes the
    // Charge Brackets slab for its weight, and is refused at billing / redemption when there is
    // no slab either. Off = the product's own percentages are used exactly as entered, zero
    // included (the behaviour before 14 Nov 2026).
    'metal_charge_fallback' => (bool) env('METAL_CHARGE_FALLBACK', true),

    // New Year announcement 2027 (user 2026-12-31): the first day of the new rules — ranking BV
    // less the Sales Incentive, the LJW27ddmm… distributor ID, the dealer contract without the
    // Interior row. Bills / contracts dated before it keep the old rules.
    'ny2027_from' => env('NY2027_FROM', '2027-01-01'),
];
