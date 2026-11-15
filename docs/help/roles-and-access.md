---
title: Roles and access
summary: Super Admin, CEO, member and platform team; what each can do; when access is paused.
audience: [everyone]
section: start
order: 20
screens: [profile]
---

# Roles and access

## One account, one or more companies

Each person has **one account** (one email, one password) for the whole
platform. The account can belong to several companies. In each company it has
a **membership** with:

- a **level**: CEO or Member;
- a **department** (members only), such as Sales or Tech Support;
- a set of **permissions** (switches), which say what the person may do in that
  company. See [Permissions reference](permissions-reference.md).

So the same person can be a CEO in one company and a member in another, with
different permissions in each.

## The roles

### Member

A member works inside their company with the permissions their CEO set. A
member can:

- see their own [profile](my-profile.md), including their AI settings and budget;
- ask for an AI [boost](boosts.md);
- see the [activity log](activity-log.md): their own actions, or more if they
  hold the M1 or M2 permission;
- manage their own [security](security-page.md).

Members do not need two-step verification, but can turn it on. Members in the
**Platform team** department must use it.

### CEO

A CEO sees everything in the company and manages its people. On top of what a
member can do, a CEO can:

- open **People** and **Departments**: place people in departments, change
  their permissions, disable and enable their access to the company;
- add, edit and retire departments;
- see the company's whole activity log, including what the Super Admin did in
  the company, and export it as CSV;
- answer boost requests and grant boosts to members.

A CEO cannot:

- invite people (the Super Admin sends invitations);
- change their own access, another CEO, or people in the Platform team;
- change anyone's level;
- set a person's AI model, effort or budget (the Super Admin does this);
- boost themselves, another CEO or the Platform team.

A CEO **must** use two-step verification and is signed out 12 hours after
each sign-in.

A CEO starts with these permissions: R3, K5, M2, M3, M4, C1 and C4. Managing
people and departments comes with the level itself, not from a permission.

### Super Admin

The Super Admin runs the platform. The Super Admin holds every permission in
every company and is the only one who can:

- add companies and their contracts;
- invite people and change a person's level;
- disable an account everywhere and reset someone's two-step verification;
- set up AI providers, models, task routing, spending caps and per-person AI settings;
- connect a company's website and work with its product families and sources;
- see the platform-wide activity log.

The Super Admin must use two-step verification and is signed out 12 hours
after each sign-in.

### Platform team

Every company has a department called **Platform team**. It is for the
platform operator's own staff who work inside a client company. People in it
must use two-step verification and are signed out after 12 hours. Only the
Super Admin can place people in it or change them. The company's CEO can see
them and their activity but cannot edit them.

## Who can do what

| Action | Member | CEO | Super Admin |
|---|:-:|:-:|:-:|
| Sign in, change own password, set up two-step | ✓ | ✓ | ✓ |
| See own profile and own activity | ✓ | ✓ | ✓ |
| Ask for a boost | ✓ | ✓ | |
| See the department's activity | with M1 | ✓ | ✓ |
| See the company's whole activity | with M2 | ✓ | ✓ |
| Export the activity log as CSV | with M4 | ✓ | ✓ |
| Manage people and departments | | ✓ (members only) | ✓ |
| Grant and answer boosts | | ✓ (members only, no model) | ✓ |
| Invite people, change levels | | | ✓ |
| Companies, contracts, accounts | | | ✓ |
| AI providers, routing, caps, per-person AI | | | ✓ |
| Site connection, families, sources | | | ✓ |

## When access is paused

A company's people can work only while one of its contracts is **active** and
its dates cover today. Otherwise they see **Access to (company) is paused**
instead of Brain Bank. Nothing is lost: their work and the company's knowledge
are kept. From that page they can switch to another company they belong to, or
sign out. Ask the person who looks after your company's account to renew the
contract.

A person whose account is not part of any active company sees **Your account
has no workspace**.

The Super Admin can still open a paused company and sees a warning at the top
of every page: "(company) has no running contract."

## Disabled access

There are two ways to stop someone:

- **Disabled in a company** (by the CEO or the Super Admin, on the person's
  page): the person can no longer work in that company. If it was their only
  company, their open sessions end too. Their history and their name on
  approvals stay.
- **Account disabled** (by the Super Admin, on Accounts): the person cannot
  sign in anywhere. Open sessions and password links end at once. Nothing is
  deleted.
