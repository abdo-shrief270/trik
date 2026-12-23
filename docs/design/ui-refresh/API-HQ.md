# APIs the approved HQ and status screens need (backend)

**First check each one against the contract and the code: some exist already** (plan prices per currency, the currency override). Build what is missing, smallest useful version.
List in the PR what already existed, what you built and what you left out. Feature flags are a separate package (`FLAGS.md`): don't touch them.

**Must have**
1. Workspaces list (H2): plan, state, last active, "needs a look" reasons, with filters.
2. Workspace tabs (H26 to H29): members with last active and two-step state, open invitations; support access history; one merged, filtered audit list; timeline kinds.
3. Users (H6, H7): filters (not verified, no two-step, locked), unlock a locked account with a reason.
4. Desk (H8, H9): first reply time, saved replies, put a support access link on the ticket.
5. Audit (H19): filters by person, action and step-up; CSV export, itself audited.
6. Deletions (H10): counts of what a deletion removes, before approval.
7. Staff (H18): what each role may do, read from the real role map, and last active.
8. Coupons (H16) latest uses; plans (H15) subscribers and revenue per plan.
9. Health (H11): provider state per number, and the reason behind each signal.
10. Status page (C9 to C11): the incident's title in both languages in the list, duration, kind filter.
11. Seller side: what's-new feed with an unread count (A11) and "send weekly instead" on unsubscribe (A12).

**Must hold:** HQ never shows message text. Every read of a customer's data by staff follows the existing support-access rules. No new way to act as a seller. No release or rollback
from HQ: production changes only through a GitHub release.
