# TSL Business - UI/UX Design System

## Product Experience
TSL Business must feel like a modern finance application, not an old accounting database.
The interface should be calm, fast, trustworthy, information-dense when needed, and simple for non-accountants.

## Core Principles
1. Rule-first: financial truth comes from deterministic accounting rules.
2. Progressive complexity: Simple Mode for owners; Professional Mode for accountants.
3. Explainability: important numbers must drill down to accounts, journals, source documents and provenance.
4. Reversible confidence: high-risk actions use preview, approval, confirmation, reversal and audit history.
5. Responsive by design: desktop, tablet and mobile/PWA are first-class experiences.
6. AI is visibly optional: AI actions are labeled, permissioned and auditable.
7. Accessibility: keyboard navigation, WCAG-aware contrast, readable tables and explicit status labels.

## Visual Language
- Brand: deep navy + electric blue.
- Positive/accounting completion: green.
- Warning/review: amber.
- Error/overdue/destructive: red.
- AI/special intelligence: purple may be used sparingly.
- Cards: white/soft surfaces, 12-16px radius, subtle shadow.
- Tables: dense but legible; sticky headers for long financial lists.
- Forms: 44px minimum control height on touch interfaces.
- Buttons: one clear primary CTA per panel whenever possible.

## Typography
Use Inter or a metrics-compatible modern sans serif.
Financial figures use tabular numerals where supported.
Do not use decorative fonts for financial data.

## Navigation
Desktop:
- persistent left sidebar;
- top search/command bar;
- profile/alerts/company switcher;
- module-specific secondary tabs.

Mobile:
- bottom navigation for Home, Sales, Scan/Create, Reports, More;
- contextual top bar;
- side drawer for full module list.

## Accessibility
- never communicate status by color alone;
- icon + label + color for financial/status states;
- all form fields have persistent labels;
- focus visible on keyboard navigation;
- minimum 4.5:1 body-text contrast target;
- modal focus trap and escape behavior;
- error summary + inline field errors for complex forms.
