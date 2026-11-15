---
title: Defect report reference
summary: Every kind of defect the catalog check finds, what triggers it, and how to fix it on the site.
audience: [super-admin, site-admin]
section: catalog
order: 40
screens: []
---

# Defect report reference

The defect report checks each product of a family's latest complete export by
fixed rules. It reads the product content, the short description and every
text field of the product. The site's own technical fields (names that start
with an underscore) are skipped.

## Duplicate code

**What:** the same product code (SKU) on more than one product. Case and
spaces at either end are ignored. Codes are compared across the current export
of every checked family of the company. A product sent in two families counts
once.

**Fix:** give each product its own code. Duplicate codes make products
impossible to tell apart for buyers, search and Brain Bank itself.

## Missing field

**What:** one of these is empty:

- the product name;
- the product code;
- the description (both the content and the short description are empty);
- the image;
- a datasheet (no PDF attachment and no PDF link);
- a specification field of the product (layout fields are skipped).

A price is **not** required.

**Fix:** fill in the field on the site.

## Broken HTML

**What:** the product text has a tag that is never closed, a closing tag with
no opening, tags closed in the wrong order, or a tag cut before its `>`. End
tags that HTML allows to leave out (such as `p`, `li`, `td`) are not reported.

**Fix:** open the product in the editor's code view and correct the tags.
Broken HTML can break the page layout and confuses anything that reads the
text.

## Leftover markup

**What:** something left over from copying or from old tools:

| Found | Typical cause |
|---|---|
| Word formatting | Text pasted from Microsoft Word. |
| Page-builder shortcode | A shortcode from a page builder that no longer renders. |
| Inline font or colour style | Fonts or colours set by hand inside the text. |
| `<font>` tag | Very old formatting. |
| Script or style in the text | Code inside the product text. |
| HTML shown as text | Tags that were escaped and now show as `<p>` on the page. |
| Doubled entity | `&amp;nbsp;` and similar, from text encoded twice. |
| Escaped line break | `\n` or `\r\n` showing as text. |
| Empty paragraphs | Two or more empty paragraphs in a row. |
| Leftover comment | An HTML comment that is not an editor block marker. |
| Markdown | `**bold**` or `# heading` that was never converted. |
| Placeholder text | Lorem ipsum, TBD, TODO, XXX, "[insert". |

**Fix:** clean the text on the site, usually in the editor's code view.

## Contradictory values

**What:** the product states the same specification twice with different
values. Brain Bank compares the specification fields, WooCommerce attributes,
two-column table rows and "Name: value" lines in the text. Values are compared
without case, spaces, degree signs or dash styles, and by their numbers. It
also reports a sale price that is not below the regular price, and "out of
stock" with stock on hand.

**Fix:** decide which value is right and correct the others. These are the
most important defects: a buyer cannot know which value to trust.

## Too many terms

**What:** a product is linked to **15 or more** terms of one taxonomy, for
example every industry at once. It usually means terms were assigned
automatically.

**Fix:** keep only the terms that really apply.

## Cut by the connector

**What:** a value was so long that the connector cut it to keep the product
under 512 KB.

**Fix:** check that field on the site. Very long values are usually pasted
data or code by mistake.

## Notes

- Draft, pending and private products are checked like published ones; their
  status is shown on each product.
- The report is rebuilt from scratch on every check.
- The report can be downloaded as CSV from the family's page.
