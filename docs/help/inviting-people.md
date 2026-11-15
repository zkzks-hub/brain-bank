---
title: Inviting people
summary: Send an invitation, choose level and department, copy the link when mail is not set up, send again or cancel.
audience: [super-admin]
section: platform
order: 20
screens: [platform.invitations.create, platform.invitations.store, platform.invitations.resend, platform.invitations.destroy]
---

# Inviting people

Only the Super Admin invites people. Open the company (Companies, the company)
and press **Invite** in its People section, or **Invite** on the company's
People screen.

## Send an invitation

1. Enter the person's **Name** and **Email**.
2. Choose the **Level**:
   - **CEO**: sees everything in the company and manages its people. Must use
     an authenticator app.
   - **Member**: reviews and works on the knowledge their permissions allow.
3. For a member, optionally choose a **Department**. Their permissions start
   from the department's defaults. Choose later leaves them without one. A CEO
   belongs to no department.
4. Press **Send the invitation**.

The person gets an email with a link to set a password. The link works
**once**, for **72 hours**.

## The invitation link on the company page

After sending, the company page shows the link once:

- Normally it says the email is on its way. The email is sent in the
  background and usually arrives within a few minutes. If it does not arrive,
  send the link yourself.
- If it says **The email was not sent** (mail is not set up on the server, or
  it could not be queued), copy the link and send it to the person yourself.

The link is shown only then. To get a link again, use **Send again**.

## Someone who already has an account

If the email already has a Brain Bank account, no invitation is needed: the
person gets access to the company at once, with the level you chose, and an
email telling them. Disabled accounts must be enabled first on
[Accounts](platform-accounts.md).

## Waiting invitations

The company page lists **Invitations waiting** with when each link stops
working (or **Expired**):

- **Send again** makes a new link and emails it. The earlier link stops
  working.
- **Cancel** ends the invitation. Its link no longer works.

Only one invitation per email can wait at a time. If you try again, Brain Bank
asks you to send the waiting one again instead.
