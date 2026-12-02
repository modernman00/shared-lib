---
name: ui-6state-qa
description: Global Design Standards v2.0, British English invariants, 6-State UI verification, and Desktop/Mobile dom_audit.js browser QA workflow.
---

# UI Polish & 6-State Browser QA

Apply this checklist to every Blade template, Alpine.js component, and frontend pass across the portfolio.

## 1. Design & Accessibility Invariants (v2.0)

- **British English (`en-GB`):** All user-facing copy, tooltips, placeholders, and button labels must use British spelling (`organise`, `optimise`, `customise`, `colour`, `behaviour`, `centre`, `enquiry`, `licence`, `mould`).
- **Touch Targets & Spacing:** All interactive controls must be at least `44x44px` (`min-h-[44px] min-w-[44px]`) with `>= 8px` (`gap-2`) separation, adhering to an 8pt spacing grid.
- **Text & Button Integrity:** Buttons and pills must enforce `white-space: nowrap; flex-shrink: 0;`. Dynamic strings must use `line-clamp-2` or `text-overflow: ellipsis` with a native `title="..."` attribute — never mid-word truncation.
- **WCAG AA Contrast:** Minimum `4.5:1` for body text (`3:1` for large headers). Never place dark text on red or faint text on light surfaces.
- **Tactile Feedback & Spinners:** Every state-changing button must show `ScoreTenantSpinner.start(btn)` / `data-spin="true"` on submit and define hover, active (`active:scale-[0.98]`), focus-visible ring, and disabled states.
- **Alpine.js Invariant:** Avoid `document.getElementById`; use declarative `x-data`, `x-show`, `x-collapse`, `x-trap.noscroll`, and `x-cloak`. Every Blade `<form>` must include `@include('csrf')` or `@csrf`.

## 2. The 6-State Verification Checklist

1. **Happy Path:** Balanced visual hierarchy leading directly to the primary CTA.
2. **Extreme Lengths:** Test 3-character and 80-character titles/names without layout breakage.
3. **Empty State:** Helpful empty-state card with a clear primary action when 0 records exist.
4. **Submitting State:** Spinner active and duplicate submissions blocked.
5. **Error / Offline State:** Clear, actionable recovery message (`$toast()` / inline alert).
6. **Skeleton / Loading State:** Clean placeholder layout while fetching data.

## 3. Browser QA Verification

Open `$_ENV['APP_URL']` on **Desktop (`1440x900`)** and **Mobile (`390x844`)** in a single-worker run, execute `scripts/dom_audit.js` (`window.runSovereignDomAudit()`), and confirm `passed: true` (`0` violations), `0` horizontal overflow, and `0` console errors.
