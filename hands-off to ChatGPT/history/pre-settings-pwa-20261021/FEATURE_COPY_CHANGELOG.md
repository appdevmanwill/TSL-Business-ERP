# TSL Business — Product Copy & Jargon Elimination Changelog
**Document Version:** 1.0.0  
**Date:** October 21, 2026  
**Audited Baseline:** Git commit `49d9317` (`antigravity/settings-pwa-owner-review`) on top of `4fe8aab`  
**Standard Enforced:** Anti-Slop Writing Rules (Active voice, direct facts, cut filler phrases, eliminate developer template slogans)  

---

## 1. Overview & Principles

In accordance with user global preferences and product development philosophy, all public-facing screens and administrative settings in TSL Business were audited for prototype jargon, technical developer phrases, and misleading claims. 

### Core Guidelines Followed:
1. **Cut developer template slogans:** Removed phrases such as "Rules First Architecture" and "Rules First, AI Second" from promotional headings.
2. **Eliminate unsupported marketing guarantees:** Replaced unqualified claims of "Complete statutory compliance" and "Guaranteed profitability" with factual statements about ledger balance and double-entry arithmetic integrity.
3. **Direct, active voice:** Put the business owner in the room ("Manage your business logo...", "Track your projects...").
4. **Preserve safety rules truthfully:** Replaced abstract AI concepts with clear operational boundaries: "Your financial records follow consistent accounting rules. Optional AI can explain information but cannot change your books."

---

## 2. Screen-by-Screen Copy Audit

### A. Authentication & Onboarding

| Screen | Location | Before (Developer / Prototype Copy) | After (Professional Business Copy) | Rationale |
| :--- | :--- | :--- | :--- | :--- |
| **Login** | Left Brand Hero | *"TSL Business Financial Engine — Rules First Architecture"* | *"TSL Business — Professional Accounting"* | Eliminated internal technical architecture slogan from marketing view. |
| **Login** | Left Hero Body | *"Deterministic double-entry core with zero hallucinations and strict ledger invariants."* | *"Professional double-entry bookkeeping, invoicing, and financial management for growing enterprises."* | Translated backend terminology into value-driven business prose. |
| **Register** | Subtitle | *"Create your enterprise accounting tenant with automated double-entry ledger bootstrapping."* | *"Enterprise accounting and multi-entity financial management built for clarity, compliance, and growth."* | Removed developer jargon ("ledger bootstrapping", "tenant"). |

---

### B. Dashboard & Overview

| Screen | Location | Before (Developer / Prototype Copy) | After (Professional Business Copy) | Rationale |
| :--- | :--- | :--- | :--- | :--- |
| **Dashboard** | Main Heading | *"TSL Business Financial Engine"* | *"Financial Management Dashboard"* | Replaced engineering engine label with clear screen purpose. |
| **Dashboard** | Subtitle | *"Real-time company overview and transactional ledger state"* | *"Ledger-derived KPIs for Synthetic Owner Preview Business (NGN)"* | Specified active company and functional currency directly. |
| **Dashboard** | Health Section | *"Health Check: Complete Statutory Compliance"* | *"Financial Health & Integrity"* | Removed unsubstantiated statutory compliance claim. |
| **Dashboard** | Health Badge | *"Ledger Status: 100% Invariant Compliant"* | *"Trial Balance: Balanced (100/100 General Ledger Balanced & Healthy)"* | Used recognizable accounting terminology (Trial Balance). |

---

### C. Financial Statements & Reports (V01, V07)

| Screen | Location | Before (Developer / Prototype Copy) | After (Professional Business Copy) | Rationale |
| :--- | :--- | :--- | :--- | :--- |
| **Reports** | Header Subtitle | Hardcoded string *"Period: 2026-01-01 to 2026-10-21"* regardless of user filter | Dynamic string bound to server reporting dates: `Period: {from} to {to}` | Fixed V01: Uncoupled hardcoded subtitle from real server state. |
| **Reports** | Balance Sheet Header | *"Balance Sheet Summary (Statutory)"* | *"Balance Sheet Summary — As at {to}"* | Replaced statutory buzzword with factual closing date. |
| **Reports** | Integrity Audit | *"100 Complete Statutory Compliance"* | *"100 General Ledger Health: Verified (Rule-first statutory checks)"* | Fixed V07: Replaced legal compliance claim with verified double-entry health. |

---

### D. Settings & PWA Management

| Screen | Location | Before (Developer / Prototype Copy) | After (Professional Business Copy) | Rationale |
| :--- | :--- | :--- | :--- | :--- |
| **Settings** | Main Heading | *"Company Settings & Preferences"* (scattered sections) | *"Company Settings & System Preferences"* (structured 9-tab navigation) | Consolidated navigation into coherent business categories. |
| **Settings** | PWA Panel | Empty card with inert text field | *"Progressive Web App (PWA) Diagnostics"* with live status cards (Manifest, Service Worker, Security Context, Installation Readiness) | Replaced empty form with truthful, real-time device diagnostics. |
| **Settings** | PWA Cache | No controls | *"Version & Safe Update Management"* with "Clean Public Asset Cache" and "Check for Updates" | Provided low-code maintenance actions with safety disclaimers. |
| **Settings** | SMTP Section | Form claiming active sending without transport | *"Email Delivery Configuration (SMTP)"* with status badge *"Not Fully Configured"* and masked secret guidance | Prevented deceptive impression of working email dispatch. |
| **Settings** | AI Policy | Editable toggles suggesting active AI | *"AI System Readiness & Privacy Ceiling"* with clear disclosure: *"Advisory Only: AI features cannot create, post, edit, or reverse financial records."* | Clarified server-enforced `AI_MODE=off` policy without marketing exaggeration. |

---

### E. Source Documents & Sales Invoices (V04, V05)

| Screen | Location | Before (Developer / Prototype Copy) | After (Professional Business Copy) | Rationale |
| :--- | :--- | :--- | :--- | :--- |
| **Invoice Create** | Calculation Notice | *"authoritative on persist"* | *"Client Preview Estimate (Server calculated totals are authoritative on persist)"* | Retained technical truth while clarifying that displayed numbers are preview estimates. |
| **Invoice Create** | Line Items Table | Generic squished table without mobile scroll | Responsive table wrapper (`min-width: 580px`) with accessible labels for every input field | Fixed V04 and V05: Clean mobile scrolling and full screen reader accessibility. |

---

### F. Migration Studio & Projects (V08)

| Screen | Location | Before (Developer / Prototype Copy) | After (Professional Business Copy) | Rationale |
| :--- | :--- | :--- | :--- | :--- |
| **Migration** | Studio Header | *"Automated ERP Data Migration Engine"* | *"Financial Data Migration Studio"* | Grounded feature expectations in reality. |
| **Migration** | Scope Disclosure | *"One-click seamless transfer from QuickBooks, Xero, and Sage"* | *"Import historical charts of accounts, opening balances, and contact directories from standard CSV templates. Complex ERP multi-year transitions require verified data reconciliation before ledger posting."* | Truthfully disclosed CSV template scope and eliminated fake "one-click" promises. |
| **Projects** | Center Header | *"Autonomous Project Profitability Suite"* | *"Project Costing & Budget Management"* | Replaced buzzwords with practical project accounting descriptions. |
