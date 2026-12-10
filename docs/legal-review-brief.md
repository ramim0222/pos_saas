# Legal review brief: Dokan terms of service and privacy policy

For the lawyer reviewing Dokan's public terms (`/terms`) and privacy policy
(`/privacy`). Both live in `resources/js/Pages/Front/Legal.jsx`. They were
written to describe what the software actually does; nothing in them has been
reviewed by a lawyer yet.

## What Dokan is

Online software for shops in Bangladesh: a point-of-sale till (which also works
offline for cash sales), stock, purchasing, customers and loyalty points,
reports and staff accounts. Shops sign up on the website, get a 14-day free
trial, then pay monthly or yearly in taka through bKash. Dokan hosts
everything; shops use it in a web browser.

Two kinds of personal data:

- **Account data** (store owners and their staff: name, email, phone,
  password hash). Dokan decides how this is used.
- **Store data** (each shop's customers' names, phone numbers and purchase
  history; sales; suppliers). The shop decides what to record; Dokan processes
  it to run the service.

## Commitments the documents make today

Please confirm each is acceptable, or tell us what to change.

| Commitment | Where | Notes |
|---|---|---|
| 14-day free trial, no payment details | Terms: trial and payment | |
| Prices in taka; "the price shown is the price you pay" | Terms; pricing page | Is VAT on our subscription included, and must invoices show it? |
| No automatic charges; 7-day grace period, then read-only | Terms | Enforced by the software |
| Refund of a payment if asked within 7 days of a paid period | Terms; pricing FAQ | Handled by hand |
| At least 30 days' email notice before a price change affects a renewal | Terms | |
| Upgrades charged pro rata; downgrades at next renewal | Terms | Enforced by the software |
| Unpaid stores may be deleted after 90 days; sooner on request | Terms | `stores:prune` warns the owner and deletes automatically once switched on (off by default) |
| Backups containing a deleted store are gone within 14 days | Terms; privacy | Backups on the server and their off-site copies are both kept 14 days |
| Offline sales lost if the device is wiped before syncing are not recoverable | Terms: offline till | |
| Liability limited to fees paid in the previous 12 months; no indirect losses | Terms: liability | Is this enforceable in Bangladesh against small businesses? |
| Governed by the laws of Bangladesh | Terms | Which courts? |
| Support staff may view a store as its owner sees it, with a recorded reason; every visit is logged | Privacy: how we use it | Does this need the owner's consent each time, or is the policy enough? |
| Only necessary cookies; no analytics or advertising | Privacy | True today |
| Recipients: hosting provider, cloud storage for backup copies, email provider, bKash, authorities where required | Privacy | Do we need to name the providers? |
| Error logs kept 14 days; billing records as long as the law requires | Privacy | What period does the law require? |

## Questions

1. **Data protection law.** Which Bangladeshi rules on personal data apply to
   us now, and what do they require of a software provider holding shops'
   customer data (registration, consent wording, breach notification, a named
   contact person)?
2. **Where data is stored.** Our servers and the off-site backup copies may be
   outside Bangladesh (for example a Singapore or EU data centre). Is that
   allowed, and does the policy need to say so?
3. **Our role for store data.** We describe the shop as responsible for its
   customers' data and ourselves as processing it for the shop. Is that the
   right framing, and do we need a separate data processing agreement with
   each shop?
4. **Shops' customers.** A shop's customer never signs up with us. Is it
   enough that the policy tells them to contact the shop?
5. **Our own VAT.** Do we charge VAT on subscriptions, and what must appear on
   the invoices shops download from Billing?
6. **bKash.** Anything in bKash's merchant terms that our terms must reflect
   (refunds, disputes, chargebacks)?
7. **Accepting the terms.** Sign-up has a required checkbox linking both
   documents, and we record when each store signed up. Is that sufficient?
   Staff invited by an owner don't tick a box; should they?
8. **Changes.** We promise to email owners before significant changes. Is
   notice enough, or must they accept again?
9. **Bangla version.** The website is now in Bangla; the terms and privacy
   policy will be translated after your review. If the two versions differ,
   which one should prevail, and should the documents say so?

## What we need back

- Edited text for both documents (or tracked changes).
- Anything the software must do differently to match the law (for example a
  consent step, a retention period or a deletion process); we'll build it.
- Whether the Bangla translation needs your sign-off too.
