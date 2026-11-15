---
title: Sources and allowed hosts
summary: Where each product's facts will be read from, the allowed host list, snapshots, fetching again and downloading.
audience: [super-admin]
section: catalog
order: 50
screens: [platform.companies.sources, platform.companies.sources.allow, platform.companies.sources.disallow, platform.companies.sources.show, platform.companies.sources.fetch, platform.companies.sources.download]
---

# Sources and allowed hosts

A **source** is a document a product's facts will be read from. Brain Bank
keeps a dated copy (a **snapshot**) of each one, with a fingerprint (sha256),
so every fact can later point to the exact document it came from. Open
**Companies**, the company, **Product families**, **Sources**.

Inside the company the same screen is on the knowledge desk (**Families**,
**Sources**), where people with K1 can also fetch again and change the allowed
list. What they read is [Sources on the knowledge desk](knowledge-sources.md).

## Three kinds of source

| Kind | Where it comes from | Who gets it |
|---|---|---|
| Product page | The product's page on the site (published products only) | Sent by the site |
| Datasheet | PDF attachments and PDF links of the product | Sent by the site when on the site's own address; fetched by Brain Bank when on another host |
| Manufacturer page | Other links in the product text, up to 20 per product (images, scripts and archives skipped) | Fetched by Brain Bank |

Sources are listed automatically after each export of a family.

## Allowed sources

Brain Bank fetches outside pages **only** from the hosts on the company's
allowed list. The list starts **empty**. Add manufacturer sites, standards
bodies and the regulator only. Nothing else on the web is fetched.

- To add a host, type it under **Host** (for example `impinj.com`) and press
  **Allow**. A host also covers its subdomains, and "www." is ignored.
- **Linked from products, not allowed** lists the hosts the product text links
  to that are not allowed yet, with the number of links. Press **Allow** next to
  one if it is a primary source, such as the manufacturer. Leave out shops,
  distributors, competitors and social media.
- **Remove** takes a host off the list. Snapshots already stored are kept.

## The sources list

Filter by **Family** and **Type**, and by state with the tabs:

| State | Meaning |
|---|---|
| Stored | A copy is kept. |
| Waiting for the site | The site has not sent this file yet. It comes with the next send of the family. |
| Waiting to fetch | Brain Bank will fetch it shortly. |
| Failed | It could not be fetched after 3 tries. |
| Not allowed | Its host is not on the allowed list, so nothing is fetched. |

Each row shows the product, the type, the host and path, the state and the
date and size of the last copy.

## A source's page

- The address (opens in a new tab), where it comes from (**Sent by the site**
  or **Fetched by Brain Bank**), when it was first seen and when its content
  was last confirmed.
- **Stored copies**: each different version, with when it was stored, its
  fingerprint, size and type. A new copy is kept only when the content
  changed; otherwise only "last confirmed" moves on.
- **Download**: saves the copy as a file. Copies are never opened inside Brain
  Bank, for safety.
- **Fetch again** (outside sources on an allowed host): fetches it now. Site
  files are refreshed by sending the family again from the site.

If the last try failed, the page says why and whether it will be tried again.

## When sources are fetched again

- Outside sources stored more than **30 days** ago are fetched again when the
  family is sent again.
- **List again** on the family's page lists the sources of the current export
  again.

## Limits

Outside fetches follow at most 3 redirects, each on an allowed host, and only
public addresses. A fetch gives up after 15 seconds (redirects included) or 8 MB. Only web pages,
PDFs and plain text are kept. Files from the site may be up to 6 MB.
