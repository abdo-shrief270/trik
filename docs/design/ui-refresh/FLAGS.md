# Feature flags v2 (backend)

Goal: publish the full app once, then decide from HQ who sees each feature and when. Screens: H21 to H25, S30, W60, W61, M9.
Today: `apps/api/config/trik.php` (`features`), `app/Support/Features/Features.php`, `workspace_features`, `PUT /admin/workspaces/{workspace}/features/{feature}`.

## Who wins, in order
1. **Emergency off**, whole app. Beats everything, System Lab included.
2. The workspace's own override, on or off, with an optional end date. (System Lab workspaces: everything on, after their override, as today.)
3. **The plan** the workspace is on, when the feature's state is "by plan".
4. The feature's state: off, picked customers, by plan, everyone.
5. No row in the new tables: exactly today's config default. **Deploying this changes nothing for anyone.**

Put this in one resolver used by `Features::enabled()`, `Features::all()` and the `feature:` middleware, returning the result and the deciding rule.

## Rollout
- A change can be now, at a date, or in steps (percent and date each). **Dates are evaluated when read**, so a feature turns on at its minute even if
  the scheduler is down; the cached state must expire at the next change. The scheduler only writes the audit entry and sends notices.
- A workspace's place in a percent step is a stable hash of feature and workspace: raising the percent never turns anyone off.
- Pause, resume, roll back, reschedule with a reason, and "pause all releases".
- Dependencies (`deposits` needs `risk_actions`, which needs `risk`) are declared in code. A feature whose need is off resolves to off, with that as the
  reason; the API offers to turn both on in one change. No cycles (test it).

## What sellers get
`GET /workspace/features` keeps its present shape and adds, additively, per feature: view (`on`, `locked`, `coming_soon`, `hidden`), the plan that includes it, new since,
seen by this person. Never expose internal stages, reasons, percentages, other customers or unreleased hidden features to sellers: a hidden feature is
simply absent from the new list. Also "tell me when it's ready", "ask the owner to upgrade", and an owner hiding a feature from their own team (display only).

## HQ
List and detail with the result and why, customers per rule, plan matrix (features and existing limits), release calendar, one workspace's features, and a preview of
how many workspaces a change turns on and off before saving. Staff permissions follow the existing HQ role map; every change needs a reason and is audited;
app-wide changes and emergency off need step-up. Editing a plan says what happens to current customers and never cuts a feature mid-period without a choice.

## Must hold
- Turning a feature off never deletes data. Work already waiting stays, as each module does today.
- Resolution stays one cached read per request (`Generational`), no query per feature. Cache or catalog trouble behaves as today, and never turns on what is off.
- `deposit_links` and other features refused in production by code stay refused whatever a flag says.
- New tables are registry tables; migrations additive and safe while the previous release serves.
- Tests: every precedence pair, dates at the boundary, percent stability, dependencies, override expiry, plan change, cache invalidation across workers, nothing changes
  with empty tables, and that sellers can't read or write anything of HQ's.
