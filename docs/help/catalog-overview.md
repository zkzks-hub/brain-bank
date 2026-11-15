---
title: How the catalog intake works
summary: How a company's website sends its products to Brain Bank, and what happens to them after.
audience: [super-admin, site-admin]
section: catalog
order: 0
screens: []
---

# How the catalog intake works

Brain Bank builds a company's knowledge from its own product catalog. The
catalog arrives from the company's WordPress website through the **Brain Bank
Connector** plugin, one **family** of products at a time.

```
Company website (WordPress + connector)
   │  1. Send a family: products in signed parts
   │  2. Then each product's page and the site's own PDFs
   ▼
Brain Bank
   3. Defect report: rules check every product (no AI)
   4. Sources listed: product page, datasheets, manufacturer pages
   5. Outside pages fetched from the allowed hosts only
   ▼
Product families screen and Sources screen
```

## Principles

- **The site always starts the call.** Brain Bank never calls into the
  website. The connector pushes the data, so the site does not have to be
  reachable from the internet (a local copy works too).
- **Read only.** The connector only reads products. Nothing on the site is
  changed by Brain Bank or by the connector.
- **Signed requests.** Each request is signed with a secret that only the site
  and Brain Bank know, with a time stamp and a one-time id, so it cannot be
  forged or replayed.
- **Every send is kept.** Each send of a family is a separate export. The
  family's report always reads its latest complete export.
- **No open crawling.** Outside pages are fetched only from hosts the Super
  Admin allowed for the company, such as manufacturer sites.
- **Rules, not AI.** The defect report is made by fixed rules. AI is not used
  in the intake. It is used only when you press **Read the sources**, and every
  statement it returns must pass the quote check.

## The steps, and where to read more

1. Connect the site: [Site connection](site-connection.md) in Brain Bank and
   the [WordPress connector](wordpress-connector.md) on the site.
2. Send a family from the site (Tools, Brain Bank, **Send**).
3. Read the family's report: [Product families](product-families.md) and the
   [Defect report reference](defect-report.md).
4. Allow manufacturer hosts and watch the snapshots:
   [Sources and allowed hosts](sources.md).
5. Read the sources, and see what each one says about each product:
   [Statements and the quote check](statements.md).
6. See where the sources agree and disagree, and teach Brain Bank the
   company's own attribute names: [Facts and the cross-check](facts.md).
7. Fix the defects on the site and send the family again. The report is made
   again from the new export.

Background work (checks, listing and fetching sources) runs every minute on
the server, so results usually appear within a minute or two. A step that has
not moved for 10 minutes is shown as stuck and can be started again
([Product families](product-families.md#when-a-check-seems-stuck)).
