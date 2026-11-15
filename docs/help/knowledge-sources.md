---
title: Sources on the knowledge desk
summary: Where each product's facts are read from, the stored copies with their date and fingerprint, fetching a source again, and the list of allowed outside sites.
audience: [member, ceo, super-admin]
section: knowledge
order: 30
screens: [knowledge.sources, knowledge.sources.show, knowledge.sources.fetch, knowledge.sources.download, knowledge.sources.allow, knowledge.sources.disallow]
---

# Sources on the knowledge desk

A **source** is a document a product's facts are read from: its page on your
website, its datasheets, and its manufacturer's pages. Brain Bank stores a
copy of each one with its date and a fingerprint (sha256), and keeps a new
copy only when the content changed. So every fact can point to the exact copy
it was read from.

Open **Families**, then **Sources** at the top, or **Open the sources** on a
family's page.

## Who can do what

| You have | You can |
|---|---|
| Any of K1 to K5, or CEO | See every source and download its stored copies |
| **K1** Edit facts and sources | Fetch an outside source again, and change the allowed source list |

## Allowed sources

Brain Bank fetches outside pages only from the sites on this list: the
manufacturers, standards bodies and the regulator. A site also covers its
subdomains. Nothing else on the web is fetched. Your website sends its own
pages and files itself.

With K1:

- Type a site such as `impinj.com` and press **Allow**. Its waiting sources
  are then fetched in the background.
- **Linked from products, not allowed** lists sites your product texts link
  to. Allow one only if it is a primary source, such as the manufacturer.
- **Remove** takes a site off the list. Copies already stored are kept;
  nothing new is fetched from it.

Each change is in the activity log.

## The sources

Filter by family and type (product page, datasheet, manufacturer page), and
use the tabs for the state: **Stored**, **Waiting**, **Failed** or **Not on
the allowed list**. Click a product to open its source.

## One source

The page shows the address, where the source comes from (your website or an
outside site), when it was first seen and when its content was last
confirmed, and every stored copy with its date, fingerprint, size and type.

- **Download** saves a stored copy to your computer. It never opens inside
  Brain Bank.
- **Fetch again** (K1, outside sources on the allowed list) fetches the source
  now. The new copy appears within a minute or two, if the content changed.
  To refresh a file from your website, send the family again from the site.

## Troubleshooting

| You see | What to do |
|---|---|
| **Not on the allowed list** | Allow the site if it is a primary source (K1). |
| **Gave up after 3 tries** | The site did not answer or refused. Check the address, then press **Fetch again**. |
| No **Fetch again** button | The source comes from your website, its site is not allowed, or you do not have K1. |
