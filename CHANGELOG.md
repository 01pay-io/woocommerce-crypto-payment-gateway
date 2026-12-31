# Changelog

## 1.0.1 (December 2026)

- Every payment now carries a mark of its own order. A reinstalled site, or a second site on the same 01Pay account, repeats order numbers: before, an old paid payment with the same number and total could be taken for the new order.
- If the gateway cannot be reached when a webhook comes, the shop now answers with an error, so the webhook is sent again. Before, it could be lost.
- A payment of an earlier 01Pay page of the same order is recognised.
- The order can be paid after the account or the API key was changed.
- An invoice whose payment time ran out many times can still be paid.
- A second payment of the same order is written down, so that you can refund it.

## 1.0.0 (December 2026)

- First public release.
