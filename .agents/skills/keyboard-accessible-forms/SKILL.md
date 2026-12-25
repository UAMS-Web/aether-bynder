---
name: keyboard-accessible-forms
description: >-
  How to test a real editor or visitor task with the keyboard only, and to check in the same test
  that each form field has an accessible name: find the field by its role and accessible name,
  reach it and leave it with Tab and Shift+Tab, type a value, reach the save or submit button by
  keyboard and press Enter, then reopen the record in a fresh page and read the stored value back,
  with a control run showing the test fails when the field's name is wrong. Covers a Statamic
  Control Panel field (save and reopen an entry) and a front-end form (complete and submit it).
  Activate when adding or changing a Control Panel fieldtype or blueprint field, adding or changing
  a public form, writing a browser test for either, or when asked whether a form works without a
  mouse or whether its fields are labeled for assistive technology.
---
<!--
  Synced from UAMS-Web/uams-claude-skills: shared/.claude/skills/keyboard-accessible-forms/SKILL.md
  Edit it there, not here; the next sync overwrites this copy.
  Delivered to this repository through the profile(s): statamic-package, frontend.
-->
<!-- cspell:ignore labelledby -->

# Keyboard-only form tasks, and accessible field names

A form that works only with a mouse locks out anyone who navigates by keyboard or switch, and a
field without an accessible name is announced by a screen reader as "edit text", with nothing to say
what it is for. Neither shows up in a unit test or a component test. Both show up in one browser
test that does what a keyboard user does, and finds each field the way assistive technology does.

## One test checks both

Find every field by **its role and its accessible name**, never by a CSS selector, an `id` or a
`name` attribute. In Playwright that is `page.getByRole('textbox', { name: 'Office phone', exact: true })`.
The accessible name is what a screen reader announces, so a locator built on it fails exactly when a
person using one would be lost: the label is missing, not tied to the input, or says something else.
A locator built on `#office-phone` passes in all three cases.

**Then use the keyboard for everything after login.** `Tab` and `Shift+Tab` to move, typing to
enter a value, `Enter` (or `Space` on a button) to act. A `click()` or `fill()` on the field under
test skips the part being tested. Check focus after each move by comparing the element with
`document.activeElement`, so a step that lands somewhere unexpected fails at that step rather than
three steps later.

**And prove the locator can fail.** Rename the field's label (a Control Panel field's display name,
a form's `<label>` text) to something else, run the test, and confirm it fails to find the field.
Restore the label and confirm it passes again. A name-based locator that still passes with the wrong
name is matching something else, usually a partial name: pass `exact: true`.

## A Control Panel field: save and reopen by keyboard

For a fieldtype or a blueprint field in a Statamic add-on, the task is an editor changing one entry.

1. **Open the entry** on a disposable site (below) and wait until the editor has finished loading and
   moving focus; send no key before that, or the first `Tab` races the page.
2. **Reach the field by `Tab`** from a known starting point (the title field has focus on entry in
   the English Control Panel), and assert it has focus.
3. **Type the value.** Use an obviously fictional value (a `555-01xx` phone number, an
   `example.test` address).
4. **Leave and return:** `Tab` out and assert focus moved; `Shift+Tab` back and assert it returned.
5. **Reach the save button by keyboard**, found by its role and name
   (`getByRole('button', { name: 'Save & Publish', exact: true })`), pressing `Shift+Tab` or `Tab`
   in a bounded loop until it has focus, then press `Enter`. Wait for the save request and assert it
   succeeded.
6. **Reopen in a fresh page** (a new page in the same browser context, so the session holds but no
   component state carries over), find the field by its accessible name again, and assert the
   displayed value. Where the fieldtype formats what it stores, also read the stored content file
   and assert the stored form, which is a different value from the displayed one.

**Getting back to the record by keyboard is a separate step.** The steps above open the entry by URL.
A fully keyboard-only journey also reaches it from the collection listing by keyboard; a test either
covers that or says in its own description that it does not.

The opt-in pilot in `UAMS-Web/aether-fieldtypes` (`tests/Browser/`, `UAMS-Web/aether-fieldtypes#346`)
runs these steps for its office phone field: Playwright 1.60.0 and Chromium against a Statamic 6.45.0
starter site, a stored `+12025550146` shown as `(202) 555-0146` on reopen, and a "Wrong label"
display name as the failing control. Read it before writing a second one.

## A front-end form: complete and submit by keyboard

For a public form (a Statamic form, a search, a sign-up), the task is a visitor filling it in.

1. **Every field has an accessible name**: a `<label for>` tied to the input's `id`, a wrapping
   `<label>`, or `aria-labelledby` pointing at visible text. A `placeholder` is not a name (it
   disappears on typing, and not every screen reader reads it), and an `aria-label` that differs from
   the visible label makes voice control fail. Required fields and error messages are named too: an
   error is tied to its field with `aria-describedby`, so it is announced with the field.
2. **Find each field by role and name, and fill the form by keyboard**: `Tab` through the fields in
   order, type each value, and select options with the arrow keys and `Space`.
3. **Submit with `Enter`** from the submit button, found by role and name, and assert what the
   visitor sees next: the confirmation text, or the redirect.
4. **Submit an invalid value too**, and assert focus moves to the first field in error, or to a
   summary that names it, so a keyboard user is not left at the button with no way to tell what
   failed.
5. **Run the wrong-name control** on one field, as above.

Visible keyboard focus and contrast are part of the same floor and are checked separately: contrast
with the `wcag-contrast` skill, which computes the ratio rather than judging it by eye.

## Where it runs

- **A disposable site, never a real one.** Create a starter site with the add-on or theme installed
  from the checkout, a throwaway editor account with a temporary password that is never committed,
  and a sample record reset before each run. Serve it on loopback (`127.0.0.1`) and have the browser
  abort every request to another origin, so a test cannot reach a real service.
- **Opt-in, outside the default suite**, until a repository decides to run it in CI. The test is
  slow, needs a browser, and needs the site; a repository records that choice on its own ticket.
- **Do not add the browser package to the add-on's own dependencies** for an opt-in check: install it
  in the disposable site, as the pilot does, and resolve it from there.
- **Name the versions it ran on** (the browser package, the browser, the CMS) in the test's README
  and in the pull request, and the platform, as the [`supported-platforms`](../rule-supported-platforms/SKILL.md)
  rule requires.

## What this adds to the component tests

The Vitest harness in [`testing-statamic-cp-components`](../testing-statamic-cp-components/SKILL.md)
pins the add-on's own markup against stubs and cannot see how Statamic renders the field around it,
so it cannot show that the field is labeled or reachable by keyboard in the real Control Panel. This
test is the browser-driven check that skill names as its complement; it does not replace either.

## What this does not cover

- **A full accessibility audit.** This checks one task and its fields' names; landmarks, headings,
  motion, timing and the rest of WCAG are out of its reach.
- **Adding the test to a given repository.** That is each repository's own ticket.
