# Debi Payment for WooCommerce

WooCommerce gateway that collects card payments through Debi’s subscription API and mirrors Debi money state onto WooCommerce orders.

## Language

**Checkout order**:
A WooCommerce order created at store checkout that finances its total via a Debi subscription (installment plan or single charge modelled as `count=1`).
_Avoid_: parent order, WC subscription

**Inbound order**:
A WooCommerce order created from a Debi payment that was not born at checkout (donation, Debi-native recurring charge, one-off Debi payment).
_Avoid_: orphan order, ghost order

**Payment projection**:
Summarized money fields stored on a WooCommerce order (`amount_paid`, `amount_overdue`, `amount_remaining`, `payment_status`) recomputed from Debi’s current payment list. Debi remains the ledger.
_Avoid_: ledger, balance, running total

**Payments mirror** (`{prefix}debipro_payments`):
Per-site table with one row per Debi payment of the site: installment number, amounts, status, the charge / effective-charge / estimated-accreditation days, the Debi customer, and the order it was projected onto (`order_id`, 0 for a charge no order could be attributed to). Written wherever the projection is (webhook, reconcile), by `wp debipro sync-payments` and by `wp debipro sync-mirror payments`; the payment projection is the per-order summary of the rows with an order.
_Avoid_: ledger, transactions table

**Mandates mirror** (`{prefix}debipro_mandates`):
Per-site table with one row per Debi mandate (adhesion) of the site: status, card, the Debi customer, the product from its metadata, and its $0 adhesion order (`order_id`, 0 when none was created). Written by the `mandate.*` webhooks and by `wp debipro sync-mirror mandates`.
_Avoid_: adhesions table

**Payment status** (order meta `_debipro_payment_status`):
Merchant-facing health of the plan or charge: `current`, `past_due`, `paid`, or `cancelled`. Distinct from WooCommerce order status.
_Avoid_: Debi payment status, rejected (as an order-level label)

**Origin** (`_debipro_origin`):
How the Debi↔order link was born: `installment_plan` (checkout), `debi_subscription_payment`, or `debi_one_off_payment`.
_Avoid_: type, kind, source (unqualified)

**Owning site** (`metadata.blog_id`):
The site of a multisite network a Debi resource belongs to. Sites sharing one Debi account all receive its webhooks; a payment, mandate or subscription stamped for another site never creates or updates orders here and is dropped from this site's subscriptions mirror (e.g. after it is re-attributed to another site). Unstamped resources keep the default behavior.
_Avoid_: tenant, store id

**External settlement**:
An admin-recorded payment outside Debi that increases paid amount on a (possibly cancelled) checkout order so it can reach `completed`.
_Avoid_: manual capture, offline payment (unqualified)
