---
title: Departments
summary: The starting departments, adding and editing departments, starting permissions, and retiring a department.
audience: [ceo, super-admin]
section: company
order: 20
screens: [departments, departments.create, departments.store, departments.edit, departments.update, departments.retire, departments.restore]
---

# Departments

A department decides which review cards reach its people and gives new people
their starting permissions. Open **People**, then **Departments**.

## The starting departments

Every new company starts with five departments:

| Department | Starting permissions |
|---|---|
| Sales | R1, R2, R3, T4, T5, T6, M3, C1 |
| Site Engineer | R1, R2, R3, T1, T2, T3, C1 |
| Tech Support | R1, R2, R3, T3, T5, T7, C1 |
| Website Admin | W2, W3 |
| Platform team | K1, K2, K3, K4, W1, M3, C1, C4 |

The codes are explained in the [Permissions reference](permissions-reference.md).
The list on screen shows each department's codes and how many people are in
it; click the number to see them on People.

## How starting permissions work

- A person gets the department's permissions **when they join it or move into
  it**.
- Changing a department's permissions later **does not change the people
  already in it**. Change those people on their own pages if needed.
- Each person's own set can always be changed on their page.

AI defaults per department (model, effort, budget) work differently: they
follow the department live. See [AI per account](ai-per-account.md).

## Add a department

1. Press **New department**.
2. Enter a **Name** (up to 64 characters).
3. Tick the **Starting permissions**.
4. Press **Add department**.

## Edit a department

Press **Edit** on its row, change the name or the starting permissions, and
press **Save department**.

## Retire a department

Departments are never deleted, so their history stays. To stop using one:

1. Move everyone out of it first (the page says how many people are still in it).
2. Open it with **Edit** and press **Retire (name)**.

A retired department leaves the lists for new people. Press **Bring back** on
its row to use it again.

## The Platform team

The Platform team department is marked with a shield. Only the Super Admin can
edit it, place people in it or change the people in it. It cannot be retired.
Its people must use two-step verification. A CEO sees "Super Admin" in place
of the Edit button.
