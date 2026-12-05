# inTusell Connectors

[Türkçe](README.md)

> **Important:** these components **require an inTusell account.** The module
> does nothing on its own; it exists to connect your store to your inTusell
> account. Sign up at <https://intusell.com>.

This repository holds the store-side components that connect e-commerce stores
to inTusell, an AI sales assistant that answers customer questions on WhatsApp,
Instagram and web chat using the store's own data.

| Folder                         | Contents                          | Code installed on the store?       |
| ------------------------------ | --------------------------------- | ---------------------------------- |
| `prestashop/intusellconnector` | PrestaShop module (PHP), v1.11.0  | Yes — uploaded as a zip            |
| `ticimax/`                     | Connection guide only (Turkish)   | No — nothing to install on Ticimax |

For Ticimax see [ticimax/README.md](ticimax/README.md) (Turkish).

## What the PrestaShop module does

1. **One-click connection.** Enables the store webservice, generates a
   webservice key with the permissions inTusell needs and hands it to inTusell
   server-to-server. The admin never copies a key; the connection is approved
   once in the inTusell dashboard.
2. **Order status notifications.** When an order changes state
   (`actionOrderStatusPostUpdate`) the module sends a signed notification so the
   customer hears about shipping or delivery straight away.
3. **Ready-cart link.** A customer who wants to pay by card gets a link with the
   product already in the basket (and, for a customer the store knows, the
   saved address). The order and the payment happen in the store's own
   checkout. Can be switched off on the module screen.
4. **Order creation inside the store.** On a signed request from inTusell the
   module opens the order through the store's own flow, without a fake payment
   row. The same request can never open two orders (single-use nonce ledger).
5. **Signed health and catalog endpoints.** Read-only: PHP/PrestaShop version
   and the product ↔ carrier mapping that the webservice does not expose.

## Requirements

- An **inTusell account** (see above).
- PrestaShop **1.7.6.0** or newer (the module header declares 1.7.6 – 8.x).
- PHP **7.2.5 – 8.1** (no PHP 8.0-only syntax in the source).
- PHP **cURL** extension (one-click connection and order status notifications).
- The store must be reachable on a public **https** address.

## Installation

1. Get the module package:
   <https://intusell.com/downloads/intusell-prestashop-connector.zip>
   — or zip the `prestashop/intusellconnector` folder of this repository as
   `intusellconnector.zip` (the zip root must be the `intusellconnector/`
   folder):

   ```sh
   cd prestashop && zip -r ../intusellconnector.zip intusellconnector
   ```

2. PrestaShop back office → **Modules → Module Manager → Upload a module**.
3. Open the module's **Configure** screen. It turns the webservice on and
   prepares the key; the screen should show the webservice as on, the key and
   the permission count. If not, press **Reconfigure**.
4. Press **Connect to inTusell** and approve the request in the inTusell
   dashboard (signing in with your account).

### Manual setup and webservice permissions

The module writes the key and its permissions itself. To set it up by hand:
**Advanced Parameters → Webservice**, enable the webservice, generate a key and
grant the permissions listed in `Intusellconnector::$readResources` (GET) and
`Intusellconnector::$writeResources`.

## Security model (short)

- **The only secret is the store's webservice key.** Every signed channel
  between the module and inTusell uses a separate key derived from it with a
  purpose label (HMAC-SHA256; labels `intusell-prefilled-checkout-v1`,
  `intusell-order-status-v1`, `intusell-health-v1`, `intusell-catalog-v1`).
  The labels are not secret; security rests on the key.
- Signatures are compared in constant time (`hash_equals`), verified before any
  JSON is decoded, and every token carries a mandatory expiry (`exp`).
- Order status notifications sign the timestamp too; inTusell refuses requests
  outside ±300 seconds.
- The key never passes through the browser; for the one-click connection it
  travels inside an encrypted token that lives 10 minutes.
- If you suspect the key leaked, press **Regenerate key** on the module screen;
  the old key stops working immediately.

Details and vulnerability reporting: [SECURITY.md](SECURITY.md).

## Support

- General support: hi@intusell.com
- Security reports: [SECURITY.md](SECURITY.md)
- Contributing: [CONTRIBUTING.md](CONTRIBUTING.md)

## Licence

The source code is licensed under the [Academic Free License v3.0](LICENSE)
(AFL-3.0). The "inTusell" name and logo are outside the licence:
[TRADEMARKS.md](TRADEMARKS.md).
