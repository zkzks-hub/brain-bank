---
title: Facts on the knowledge desk
summary: Look through your company's facts, approve, correct or reject them, make them public or keep them internal, approve manufacturer specs in one go, and read the full history of each fact.
audience: [member, ceo, super-admin]
section: knowledge
order: 10
screens: [knowledge.facts, knowledge.facts.show, knowledge.facts.decide, knowledge.facts.visibility, knowledge.facts.bulk, knowledge.facts.undo]
---

# Facts on the knowledge desk

A **fact** is what the sources say about one attribute of one product, such as
"Read range: 6 m", with every quote behind it. Brain Bank builds facts from
the product page, the datasheet and the manufacturer's page, and compares
them without AI. The knowledge desk is where your team decides which facts are
true.

Open **Facts** in the side menu (on a phone: in the account menu, or the tab
bar when it has room).

## Who can do what

| You have | You can |
|---|---|
| **K1** Edit facts and sources | Approve, correct, reject, and send a fact back for review |
| **K2** Bulk-approve manufacturer specs | Approve many manufacturer specs in one go, and undo it |
| **K3** Make a fact public | Make an approved or corrected fact public |
| CEO | See every fact and its history, and keep any fact internal |
| Any of K1 to K5 | Open the desk and keep a fact internal |

People without one of these see no **Facts** item. The CEO gives the
switches on **People** (see [Permissions reference](permissions-reference.md)).

## The list

The tabs show the review state:

| Tab | Holds |
|---|---|
| **To review** | Facts nobody decided on, and facts that changed since review |
| **Changed since review** | Reviewed facts whose sources moved afterwards: look again |
| **Approved** | What the sources say is right |
| **Corrected** | Your team's own value replaces what the sources say |
| **Rejected** | Not true for the product: never used for answers or published |
| **All** | Every fact |

Filter by family, kind (specification, application, limit, compatibility,
other), sources (one source, sources agree, sources disagree, no source left),
visibility and attribute name. Click a product name to see only its facts.

## One fact

Click a fact to open it. The page shows:

- **Decision**: who decided and when, and the buttons you may use.
- **Visibility**: internal or public.
- **Sources**: what each source says, its exact quote, and whether it gives the
  fact's value. When sources disagree, the fact shows the value of the source
  that ranks highest: the datasheet, then the manufacturer's page, then the
  product page.
- **History**: every change, newest first. What Brain Bank found or what
  changed in the sources (shown as "Brain Bank"), and every decision with the
  person, the time, the value before and after, and the reason. History lines
  are never changed or deleted.

### Approve, correct, reject

- **Approve**: the value the sources give is right. A note is optional.
- **Correct it**: write the true value, the unit if it has one, and why. The
  fact then shows your value; the sources' value stays visible beside it.
- **Reject it**: the fact is not true for this product. Say why.
- **Send back for review**: undo a decision. The fact goes back to "Not
  reviewed" and becomes internal.

A fact that no source supports any more cannot be approved: correct it with
the true value, or reject it. When a fact had a review card, deciding it on
the desk marks the card as reviewed.

### When the sources change

Brain Bank checks the sources again whenever they are read. If an approved or
corrected fact then says something else, or its sources start to disagree, it
becomes **Changed since review** and internal again, until someone looks at it.
A rejected fact stays rejected unless the value the sources give changes. More
sources agreeing with the same value does not undo a decision.

## Public or internal

Every fact starts **internal**: it is used inside the company only. With K3,
you can make an approved or corrected fact **public**, with the reason
customers may see it, when the signed policy table lets facts of its kind be
public. Nothing leaves Brain Bank at that moment: the fact goes into the public
copy only with a signed publish batch (see [Publishing](publishing.md)). A
public fact's page says which batch put it in the public copy.

Anyone who can see a fact can make it internal again, in one click. Rejecting a
fact, sending it back for review, or a change in its sources makes it internal
too. A fact that turns internal leaves the public copy at once.

## Approve manufacturer specs in one go

Most specifications come straight from the manufacturer and need no engineer.
With K2, the list shows **Manufacturer specs ready to approve** when there are
some. They are specifications that:

- the datasheet or the manufacturer's page gives (not only your own page),
- no source contradicts,
- nobody has decided on yet.

Conflicts, claims only your own page makes, and applications or limits are
never in this list: they need a person.

Press **Review them for approval**, use the filters if you want (a family, an
attribute), look through them, then either tick some and press **Approve
ticked**, or press **Approve all**. One press approves up to 2,000 facts; press
again for the rest. Each fact's history shows the bulk approval.

### Undo a bulk approval

Right after it, press **Undo this bulk approval**. The same button is on the
history of each fact it approved. Its facts go back to "Not reviewed", except
the ones that changed since (another decision, or new sources): those are left
as they are, and the message says how many.

## Troubleshooting

| You see | What to do |
|---|---|
| No **Facts** item in the menu | You have no knowledge switch. Ask your CEO. |
| "Page not found" on a fact | It belongs to another company, or you switched company. Switch back in the workspace menu. |
| "This fact is approved already" | Someone else decided it a moment before you. Reload the page. |
| The list is empty | The family's sources have not been read yet. Facts appear after each reading. |
