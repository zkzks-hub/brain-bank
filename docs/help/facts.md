---
title: Facts and the cross-check
summary: How Brain Bank compares what each source says about a product, without AI, which source wins when they disagree, and how to teach it the company's own attribute names.
audience: [super-admin]
section: catalog
order: 70
screens: [platform.companies.families.facts, platform.companies.families.facts.check, platform.companies.attribute-names.store, platform.companies.attribute-names.destroy]
---

# Facts and the cross-check

A **fact** is what the sources say about one attribute of one product, such
as "Operating temperature: -40 to 85 °C", with every statement behind it. Facts
are built from the kept statements (see
[Statements and the quote check](statements.md)) by comparing the sources with
each other. No AI is used: the comparison is plain rules, so the same
statements always give the same facts, and it costs nothing.

Open **Companies**, the company, **Product families**, the family. Step **5.
Facts: sources compared** shows the counts, and **Open the facts** lists them.

## How sources are compared

1. **Names.** Sources name the same thing differently. Brain Bank reads the
   name in a plain form: upper and lower case, punctuation, a final "s" and a
   unit in brackets do not count, so "Operating Temperature (°C)" and
   "operating temperature" are one name. Common names in RFID product data are
   read as one: "Operating temp." and "Working temperature" are operating
   temperature; "Read distance" is read range; "IC" and "Chip type" are chip;
   "Ingress protection" is IP rating; "Size" is dimensions. Words that change
   the meaning stay: "Read range (on metal)" is not "Read range".
2. **Units.** Numbers are compared in one unit per measure: millimetres for
   lengths, MHz for frequencies, grams for weights, °C for temperatures, and
   so on. "-40 to 185 °F" is "-40 to 85 °C"; "860-960 MHz" is "0.86 to 0.96
   GHz"; "50 x 20 mm" is "20 x 50 mm". Words that do not change a number, such
   as "up to" or "max.", are not compared.
3. **Values.** Two values are the same when their numbers are equal. When one
   source wrote metric and the other imperial, a small difference from
   rounding is allowed (2%, or 1 °C), so "6 m" and "19.7 ft" agree. Values in
   words (a chip, a material) are the same when every word of the shorter one
   is in the longer one: "Monza R6" and "Impinj Monza R6" agree, but "Monza
   R6" and "Monza R6-P" do not, and "suitable" never agrees with "not
   suitable".

Only kept statements of the latest copy of each source are compared. Dropped
statements, and statements of older copies, never count.

## Agreement

| Shown | What it means |
|---|---|
| Sources disagree | Two or more sources give different values. A person decides which is right. |
| Sources agree | Two or more sources give the same value. |
| One source | Only one source says it. There is nothing to compare it with. |
| No source left | A fact a person already reviewed is no longer said by any source. It is kept for a person to decide. |

Specifications are compared attribute by attribute, so two sources can
disagree. Applications, limits, compatibility and other statements are words,
not measures: each one is its own fact, and two sources saying it make it
agree. They are never marked as disagreeing.

## Which source wins

When sources disagree, the fact shows the value of the source that ranks
highest:

1. the **datasheet**;
2. the **manufacturer's page**;
3. the **product page** on the company's site.

The datasheet is the manufacturer's own record, so it outranks the site when
they disagree; a wrong spec on the site shows up as a fact where sources
disagree, with the datasheet's value. When two sources of the same kind
disagree (two datasheets), no source outranks the other: the fact says so, and
shows what most of them say. Every source and its quote is listed under the
fact, marked **Yes** when it gives the fact's value and **Says something
else** when not.

A source can give two values for one attribute, such as two frequency bands.
They are kept together and compared as a set.

## The facts page

- **Facts**, **Sources disagree**, **Sources agree** and **One source** for the
  family.
- Tabs by agreement. When there are facts where sources disagree, the page
  opens on them.
- Filter by **Kind**, press a product's name to see only that product, or
  open **Specification names in this family** and press a name to see only
  that attribute.
- Each fact shows how its value was compared ("Compared as -40, 85 °C"), and a
  table of its sources: the source and its page, what it says, its quote, and
  whether it gives the fact's value. **Open the source** shows the stored copy.

Facts are built again by themselves whenever a source of the product is read.
**Check again** builds every product of the family again; use it for products
listed under **Products not cross-checked**, which keep their earlier facts
until a build works.

## The company's own names

When a family shows two names for one thing, such as "Max. tag read" next to
"Read range" (open **Specification names in this family**: a name with only
one-source facts is a likely candidate), add it under **Names read as the
same**:

1. **Name as the sources write it**: "Max. tag read".
2. **Same as**: "Read range".
3. Press **Add**.

The list counts for every family of the company, and the facts of every
product with statements are built again within a minute or two. **Remove**
makes the name its own attribute again. A name can be added only once; adding
it again with another **Same as** changes it. A company's list holds up to 500
names. Each change is in the activity log.

## Status

Every fact starts as a **draft**. Nothing reaches the company's staff, the
site or any visitor yet: the next step sends facts where sources disagree, and
the knowledge only people know, to the right department for review.
