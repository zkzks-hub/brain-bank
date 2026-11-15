---
title: Site sync: public facts on your own website
summary: How your public facts reach your WordPress product pages in change batches, applying and undoing a batch on the site, full batches, and what the site shows.
audience: [ceo, super-admin, member, site-admin]
section: knowledge
order: 65
screens: [site-sync, site-sync.batch, site-sync.full]
---

# Site sync: public facts on your own website

Your **public copy** (see [Publishing](publishing.md)) can also be shown on
your own website, on each product's page. Brain Bank never changes your site
by itself. Your site's connector plugin fetches **change batches**, and a
person with administrator rights on the site looks at each one and applies
it. The latest one can be undone.

Open **Site sync** in the side menu (on a phone: in the account menu). It is
there for CEOs and for people with the switches "Prepare change batches" (W1)
or "Apply and undo change batches on the site" (W2).

## What the site shows

For each product, the site shows the facts the public copy holds for it:
specifications, applications, compatibility and limits, with the company's
value (its correction when it made one). The plugin adds them as a
**Technical details** tab on the product page. Nothing else on the product
changes: its title, text, price, attributes and pictures stay as they are.

The site never shows anything the public copy does not hold. Every product's
list is checked against the public copy again at the moment the site fetches
it, so a fact made internal after the batch was made is left out.

## Change batches

A change batch lists the products whose public facts differ from what the
site shows:

- **Updated**: the product gets its whole new list of facts.
- **Cleared**: the product has no public fact any more, so its tab goes away.

Brain Bank prepares a batch by itself within five minutes of every change of
the public copy: a publish batch, a roll back, or a fact that was taken out.
Only one batch waits at a time: a newer change replaces the waiting batch
until someone on the site starts applying it. People with W2 are told on the
bell when a batch starts waiting.

When a batch takes facts off the site, or changes a value the site shows,
the screen says so. Apply such a batch soon: until then the site still shows
the old facts.

## Apply a batch on the site

On the WordPress site, open **Tools, Brain Bank**. Under **Change batches**:

1. Press **Check for changes**. The waiting batch shows with its numbers.
2. Press **See the list** to read each product with its facts before and after.
3. Press **Apply**. The plugin writes the products a few at a time and shows
   its progress. Keep the page open until it says it is done.

If it stops (the browser closed, the connection dropped), press **Resume**: it
goes on from where it stopped. Brain Bank records who applied the batch and
when, and shows it on the Site sync screen.

## Undo

The latest batch the site applied, or the one being applied, can be undone:
press **Undo** on the site. Each product gets back what it showed before,
**without** anything that is no longer public or no longer the company's
value. After an undo, Brain Bank prepares a new batch that shows what the
public copy holds now; apply it when the problem is fixed.

To take something off the site for good, change the knowledge in Brain Bank
(make the fact internal, correct it, or roll back the publish batch). The
next change batch then takes it off the site.

## Full batch

A person with W1 can press **Prepare a full batch**. It sends every product
of the public copy again, and the site clears every product the batch does
not name. Use it when the site and Brain Bank may disagree: after the site
was restored from a backup, copied to a new address, or the plugin was
removed and installed again.

## Products the site no longer has

When a product was deleted on the site, the plugin skips it and says so.
Brain Bank remembers it and sends it again only when its public facts change.

<!-- only: super-admin -->
## For the Super Admin

- Site sync needs the company's site connection (Platform, Companies, the
  company, Site connection) and the connector plugin 0.4.0 or later on the
  site (see [WordPress connector](wordpress-connector.md)).
- Batches are prepared from the public copy only. The site never receives
  anything from the internal knowledge.
- A batch the site started and did not finish for a day is shown as stopped.
  No new batch is prepared until the site resumes or undoes it.
<!-- /only -->
