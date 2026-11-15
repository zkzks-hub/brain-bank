---
title: Site connection
summary: Make the secret, switch the connection on, read the exports received, and understand refused requests.
audience: [super-admin]
section: catalog
order: 10
screens: [platform.companies.site, platform.companies.site.update, platform.companies.site.secret, platform.companies.site.export]
---

# Site connection

The company's website sends its catalog here. Open **Companies**, the company,
then **Site connection** (Open). Nothing on the site changes from this screen.

## Status

- **Connected**: the site has called. The last contact time and address are shown.
- **Waiting for the site**: switched on, no call yet.
- **Off**: requests are refused.

## Connect a site

1. Press **Make the secret**. Brain Bank shows three values **once**:
   - **Brain Bank address**
   - **Connector id** (starts with `bbc_`)
   - **Secret**

   Copy them now and enter them in the connector on the site (Tools, Brain
   Bank). The secret is stored encrypted and never shown again. If it is lost,
   make a new one.
2. Under **Settings**, optionally enter the **Site address** for your own
   reference (for example the local copy of the site). Requests are accepted
   from any address that signs them correctly.
3. Tick **Accept requests from the site** and press **Save**.
4. On the site, press **Test connection**. This screen then shows
   **Connected**.

See [WordPress connector](wordpress-connector.md) for the site side.

## Make a new secret

Press **Make a new secret** if the secret was lost or may have leaked. The old
secret **stops working at once**, so enter the new one on the site straight
after. Both actions are recorded in the activity log.

## Switch it off

Untick **Accept requests from the site** and Save. Every request is refused,
even a correctly signed one. Exports already received are kept.

A company with no running contract is refused too, like its people.

## Last refused

If the site's last request was refused, the **Connection** card says when and
why:

| Reason shown | What to do |
|---|---|
| unknown connector id | Copy the connector id again into the site. |
| the connection is switched off | Tick **Accept requests from the site** and Save. |
| no readable secret | Make a new secret and enter it on the site. |
| headers missing or malformed | Update the connector plugin. |
| the site's clock is more than five minutes off | Correct the date and time on the site's server or computer. |
| the request was too large | A request was over 8 MB. Send the family again; contact support if it repeats. |
| the signature did not match the secret | Paste the current secret again on the site. |
| a request id was used twice | Usually harmless; send again. |
| no contract covers today | Add or renew the company's contract. |

## Exports received

Each send of a family is one **export**. The table shows the family, who sent
it, its state, the number of products and when it started:

- **Complete**: every part arrived.
- **Receiving N of M**: parts are still arriving.
- **Failed**: it did not finish. The export page says why (for example a newer
  send of the same family started, or no part arrived for 24 hours). Send the
  family again from the site.

Click a family to open the export: its family on the site, products and parts
received, who sent it, from which site and connector version, when it
finished, and the list of products with code, status, site id and the date
each was last changed on the site.

**Product families** at the top of the list opens the defect reports. See
[Product families](product-families.md).
