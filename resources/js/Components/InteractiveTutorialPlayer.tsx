import React, { useEffect, useState } from "react";
import { Link } from "@inertiajs/react";
import {
  Play,
  Pause,
  ChevronLeft,
  ChevronRight,
  RotateCcw,
  ArrowRight,
  MousePointerClick,
  CheckCircle2,
  Sparkles,
} from "lucide-react";

export interface TutorialUiElement {
  id: string;
  label: string;
  kind: "nav" | "button" | "input" | "checkbox" | "badge" | "card";
  value?: string;
  checked?: boolean;
  tone?: "primary" | "success" | "warning" | "neutral";
  x: number; // % from left inside canvas
  y: number; // % from top inside canvas
  w: number; // % width
}

export interface TutorialStep {
  title: string;
  actionLabel: string; // e.g. "Click 'New Invoice'"
  plainTip: string;
  targetId: string;
  cursorX: number; // % inside mock canvas
  cursorY: number; // % inside mock canvas
  screenTitle: string;
  activeNav: string;
  elements: TutorialUiElement[];
  resultBanner?: string;
}

export interface VisualTutorial {
  id: string;
  title: string;
  shortTitle: string;
  audience: string;
  duration: string;
  summary: string;
  relatedTopics: string[];
  screenHref: string;
  steps: TutorialStep[];
}

export const VISUAL_TUTORIALS: VisualTutorial[] = [
  {
    id: "invoice-payment",
    title: "Create an Invoice, Post It & Record Payment",
    shortTitle: "Invoice & Payment",
    audience: "Sales Staff & Accountants",
    duration: "5 quick steps",
    summary:
      "See every button to press from creating a customer invoice draft all the way to marking money received.",
    relatedTopics: [
      "studio",
      "approve-post",
      "approve-paid",
      "record-payment",
      "partial-payment",
      "document-types",
    ],
    screenHref: "/documents/invoice",
    steps: [
      {
        title: "Step 1 · Open Sales & Invoices",
        actionLabel: "Click 'New Invoice'",
        plainTip:
          "From the left sidebar open Sales & Invoices, then press the blue New Invoice button at the top right.",
        targetId: "btn-new-invoice",
        cursorX: 80,
        cursorY: 22,
        screenTitle: "Sales & Invoices",
        activeNav: "Sales & Invoices",
        elements: [
          { id: "nav-inv", label: "Sales & Invoices", kind: "nav", x: 3, y: 20, w: 22 },
          { id: "btn-new-invoice", label: "+ New Invoice", kind: "button", tone: "primary", x: 67, y: 15, w: 28 },
          { id: "card-list", label: "Recent Invoices (Drafts & Posted)", kind: "card", value: "INV-000001 · Paid · NGN 10,750", x: 30, y: 40, w: 65 },
        ],
      },
      {
        title: "Step 2 · Pick Customer & Add Line Item",
        actionLabel: "Fill Customer, Item & VAT",
        plainTip:
          "Choose your customer, enter what you sold with quantity and unit price, pick VAT 7.5% if taxable, then press Save Draft.",
        targetId: "btn-save-draft",
        cursorX: 78,
        cursorY: 79,
        screenTitle: "New Sales Invoice",
        activeNav: "Sales & Invoices",
        elements: [
          { id: "in-cust", label: "Customer", kind: "input", value: "Acme Client Ltd", x: 30, y: 16, w: 31 },
          { id: "in-curr", label: "Currency", kind: "input", value: "NGN (Base)", x: 64, y: 16, w: 31 },
          { id: "in-line", label: "Line 1 · Qty × Price", kind: "input", value: "Consulting · 1 × 50,000 + VAT 7.5%", x: 30, y: 42, w: 65 },
          { id: "btn-save-draft", label: "Save Draft", kind: "button", tone: "primary", x: 66, y: 71, w: 29 },
        ],
      },
      {
        title: "Step 3 · Review & Approve the Draft",
        actionLabel: "Click 'Approve'",
        plainTip:
          "Drafts do not affect your accounts yet. Check the customer, dates, and total, then click Approve.",
        targetId: "btn-approve",
        cursorX: 52,
        cursorY: 72,
        screenTitle: "INV-000002 · Draft",
        activeNav: "Sales & Invoices",
        elements: [
          { id: "badge-draft", label: "Status: Draft (Not Posted)", kind: "badge", tone: "warning", x: 30, y: 16, w: 36 },
          { id: "card-tot", label: "Reviewed Total", kind: "card", value: "Subtotal 50,000 + VAT 3,750 = NGN 53,750", x: 30, y: 36, w: 65 },
          { id: "btn-approve", label: "Approve Invoice", kind: "button", tone: "primary", x: 35, y: 66, w: 32 },
        ],
      },
      {
        title: "Step 4 · Post to Accounting Ledger",
        actionLabel: "Click 'Post to Ledger'",
        plainTip:
          "Posting officially records your sale and customer balance in the General Ledger and lets you download the final PDF.",
        targetId: "btn-post",
        cursorX: 74,
        cursorY: 72,
        screenTitle: "INV-000002 · Approved",
        activeNav: "Sales & Invoices",
        elements: [
          { id: "badge-app", label: "Status: Approved", kind: "badge", tone: "success", x: 30, y: 16, w: 28 },
          { id: "card-tot2", label: "Ready to Post", kind: "card", value: "Dr Accounts Receivable · Cr Sales & Output VAT", x: 30, y: 36, w: 65 },
          { id: "btn-post", label: "Post to Ledger", kind: "button", tone: "primary", x: 58, y: 66, w: 34 },
        ],
      },
      {
        title: "Step 5 · Record Actual Payment Received",
        actionLabel: "Click 'Record Payment'",
        plainTip:
          "When money lands in your bank or cash, click Record Payment, select the Bank Account, choose Full or Partial amount, and confirm!",
        targetId: "btn-pay",
        cursorX: 74,
        cursorY: 72,
        screenTitle: "INV-000002 · Posted",
        activeNav: "Sales & Invoices",
        elements: [
          { id: "badge-post", label: "Status: Posted · Due NGN 53,750", kind: "badge", tone: "neutral", x: 30, y: 16, w: 46 },
          { id: "in-bank", label: "Bank / Cash Account", kind: "input", value: "1000 · Cash & Bank · Full NGN 53,750", x: 30, y: 38, w: 65 },
          { id: "btn-pay", label: "Record Payment", kind: "button", tone: "success", x: 58, y: 66, w: 34 },
        ],
        resultBanner: "Done! Invoice is marked Paid and Bank Balance updates automatically.",
      },
    ],
  },
  {
    id: "browser-ocr",
    title: "Scan a Paper Receipt or PDF (Free Browser OCR)",
    shortTitle: "Scan PDF / Receipt",
    audience: "Everyone · No Typing Needed",
    duration: "4 quick steps",
    summary:
      "Upload a scanned supplier PDF or phone receipt photo and let your browser read the vendor, date, VAT, and total for free.",
    relatedTopics: ["receipt-scanning", "vendor-bill-review", "browser-ocr-scanning"],
    screenHref: "/intake",
    steps: [
      {
        title: "Step 1 · Open Review Inbox",
        actionLabel: "Click 'Review Inbox' in sidebar",
        plainTip:
          "Open Review Inbox from the left menu and choose whether you are uploading an Expense receipt or a Supplier invoice.",
        targetId: "in-purpose",
        cursorX: 52,
        cursorY: 26,
        screenTitle: "Review Inbox",
        activeNav: "Review Inbox",
        elements: [
          { id: "nav-in", label: "Review Inbox", kind: "nav", x: 3, y: 20, w: 22 },
          { id: "in-purpose", label: "Intake Purpose", kind: "input", value: "Supplier invoice → vendor bill draft", x: 30, y: 16, w: 65 },
          { id: "in-files", label: "Source files", kind: "input", value: "Choose PDF or Receipt Photo…", x: 30, y: 44, w: 65 },
        ],
      },
      {
        title: "Step 2 · Pick Your Scanned PDF or Photo",
        actionLabel: "Keep Browser OCR ticked & click Capture",
        plainTip:
          "Select your scanned PDF (up to 12 pages) or take a phone photo. Leave Browser OCR ticked — it runs free inside your browser.",
        targetId: "btn-capture",
        cursorX: 73,
        cursorY: 79,
        screenTitle: "Review Inbox · Ready to Scan",
        activeNav: "Review Inbox",
        elements: [
          { id: "in-file2", label: "Selected File", kind: "input", value: "supplier-scan.pdf (2 pages)", x: 30, y: 15, w: 65 },
          { id: "chk-ocr", label: "Read scanned PDFs & photos in browser (free)", kind: "checkbox", checked: true, x: 30, y: 44, w: 65 },
          { id: "btn-capture", label: "Capture & extract for review", kind: "button", tone: "primary", x: 52, y: 71, w: 43 },
        ],
      },
      {
        title: "Step 3 · Watch Browser OCR Auto-Fill Fields",
        actionLabel: "Verify extracted Vendor, VAT & Total",
        plainTip:
          "Your browser reads each page locally and fills Vendor, Invoice Reference, Date, Subtotal, VAT, and Total. Always check the numbers against the file.",
        targetId: "card-ocr",
        cursorX: 62,
        cursorY: 48,
        screenTitle: "Candidate 1 · Browser OCR (PDF)",
        activeNav: "Review Inbox",
        elements: [
          { id: "badge-ocr", label: "Method: Browser OCR (Tesseract.js) · Pages 1, 2", kind: "badge", tone: "success", x: 30, y: 14, w: 65 },
          { id: "card-ocr", label: "Auto-Extracted Fields", kind: "card", value: "Apex Cloud Ltd · INV-88 · Subtotal 45,000 + VAT 3,375 = 48,375", x: 30, y: 36, w: 65 },
        ],
      },
      {
        title: "Step 4 · Save Review & Create Draft",
        actionLabel: "Tick confirmation & click 'Create Draft'",
        plainTip:
          "Nothing posts to the ledger automatically. Once amounts match your paper/PDF, save your review and create the draft for normal approval.",
        targetId: "btn-create-draft",
        cursorX: 74,
        cursorY: 76,
        screenTitle: "Candidate 1 · Verified",
        activeNav: "Review Inbox",
        elements: [
          { id: "chk-conf", label: "I checked source, amounts, VAT, and dates", kind: "checkbox", checked: true, x: 30, y: 24, w: 65 },
          { id: "btn-create-draft", label: "Create Vendor Bill Draft", kind: "button", tone: "success", x: 55, y: 68, w: 40 },
        ],
        resultBanner: "Draft created with the original PDF safely attached as evidence!",
      },
    ],
  },
  {
    id: "daily-expense",
    title: "Record a Daily Expense or Quick Income",
    shortTitle: "Daily Expense",
    audience: "Office Staff & Bookkeepers",
    duration: "4 quick steps",
    summary:
      "Log fuel, internet, transport, or walk-in cash sales quickly without writing manual debit/credit journals.",
    relatedTopics: ["safe-corrections", "comments-flags"],
    screenHref: "/transactions",
    steps: [
      {
        title: "Step 1 · Open Income & Expenses",
        actionLabel: "Click 'Income & Expenses'",
        plainTip:
          "Use Income & Expenses for everyday cash/bank money-in and money-out that does not need a formal multi-page invoice.",
        targetId: "btn-new-txn",
        cursorX: 76,
        cursorY: 22,
        screenTitle: "Income & Expenses",
        activeNav: "Income & Expenses",
        elements: [
          { id: "nav-tx", label: "Income & Expenses", kind: "nav", x: 3, y: 20, w: 22 },
          { id: "btn-new-txn", label: "+ Record Expense / Income", kind: "button", tone: "primary", x: 58, y: 15, w: 37 },
          { id: "card-tx", label: "Recent Daily Entries", kind: "card", value: "TXN-000014 · Office Internet · NGN 25,000", x: 30, y: 42, w: 65 },
        ],
      },
      {
        title: "Step 2 · Pick Expense, Bank & Category",
        actionLabel: "Select Cash/Bank & Category",
        plainTip:
          "Choose Expense (money out) or Income (money in), pick which Bank/Cash account was used, and choose the Expense Category (e.g. Operating Expenses).",
        targetId: "in-cat",
        cursorX: 62,
        cursorY: 49,
        screenTitle: "New Daily Expense",
        activeNav: "Income & Expenses",
        elements: [
          { id: "in-type", label: "Type", kind: "input", value: "Expense (Money Out)", x: 30, y: 15, w: 31 },
          { id: "in-cash", label: "Paid From", kind: "input", value: "1000 · Cash & Bank", x: 64, y: 15, w: 31 },
          { id: "in-cat", label: "Category & Description", kind: "input", value: "6000 · Operating Expenses — Generator Fuel", x: 30, y: 42, w: 65 },
        ],
      },
      {
        title: "Step 3 · Enter Amount & Save Draft",
        actionLabel: "Enter Amount & Click 'Save Draft'",
        plainTip:
          "Type the amount, choose a VAT code only if the receipt includes VAT, attach a receipt if you have one, and click Save Draft.",
        targetId: "btn-save-tx",
        cursorX: 75,
        cursorY: 75,
        screenTitle: "New Daily Expense · Totals",
        activeNav: "Income & Expenses",
        elements: [
          { id: "in-amt", label: "Amount (NGN)", kind: "input", value: "18,500.00", x: 30, y: 20, w: 32 },
          { id: "in-date", label: "Date", kind: "input", value: "2026-12-06", x: 65, y: 20, w: 30 },
          { id: "btn-save-tx", label: "Save Expense Draft", kind: "button", tone: "primary", x: 58, y: 68, w: 37 },
        ],
      },
      {
        title: "Step 4 · Confirm & Post",
        actionLabel: "Click 'Post Transaction'",
        plainTip:
          "Review the draft summary and click Post Transaction. The system automatically writes the balanced double-entry journal for you.",
        targetId: "btn-post-tx",
        cursorX: 74,
        cursorY: 72,
        screenTitle: "TXN-000015 · Draft",
        activeNav: "Income & Expenses",
        elements: [
          { id: "card-post-tx", label: "Auto Journal Preview", kind: "card", value: "Dr 6000 Operating Expenses 18,500 · Cr 1000 Cash & Bank 18,500", x: 30, y: 20, w: 65 },
          { id: "btn-post-tx", label: "Confirm & Post", kind: "button", tone: "success", x: 58, y: 65, w: 37 },
        ],
        resultBanner: "Posted! Expense now appears on your Profit & Loss and Cash Flow.",
      },
    ],
  },
  {
    id: "reports-explain",
    title: "Read Financial Reports & Verify Any Number",
    shortTitle: "Reports & Explain",
    audience: "Owners, Managers & Auditors",
    duration: "4 quick steps",
    summary:
      "Generate Profit & Loss, Balance Sheet, Trial Balance, and click any total to see the exact invoices and journals behind it.",
    relatedTopics: ["aging", "cash-accrual", "equity-notes", "sales-pipeline"],
    screenHref: "/reports",
    steps: [
      {
        title: "Step 1 · Open Reports & Statements",
        actionLabel: "Choose Date Range",
        plainTip:
          "Open Reports & Statements from the left sidebar and pick the From and To dates you want to inspect.",
        targetId: "in-range",
        cursorX: 55,
        cursorY: 25,
        screenTitle: "Reports & Statements",
        activeNav: "Reports & Statements",
        elements: [
          { id: "nav-rep", label: "Reports & Statements", kind: "nav", x: 3, y: 20, w: 22 },
          { id: "in-range", label: "Reporting Period", kind: "input", value: "2026-01-01 to 2026-12-31", x: 30, y: 16, w: 42 },
          { id: "btn-apply", label: "Refresh", kind: "button", tone: "primary", x: 75, y: 18, w: 20 },
        ],
      },
      {
        title: "Step 2 · Inspect Income Statement & Balance Sheet",
        actionLabel: "Click any number to Explain it",
        plainTip:
          "Every figure comes straight from posted double-entry journals (never guessed by AI). Click Explain beside any total to trace it.",
        targetId: "btn-explain",
        cursorX: 78,
        cursorY: 50,
        screenTitle: "Income Statement (Profit & Loss)",
        activeNav: "Reports & Statements",
        elements: [
          { id: "card-pl", label: "Sales Revenue · Net Profit", kind: "card", value: "Revenue: NGN 2,450,000 · Expenses: NGN 910,000", x: 30, y: 18, w: 65 },
          { id: "btn-explain", label: "Explain This Number →", kind: "button", tone: "primary", x: 60, y: 44, w: 35 },
        ],
      },
      {
        title: "Step 3 · View Exact Source Journals",
        actionLabel: "Review ledger proof lines",
        plainTip:
          "The Explain drawer lists every posted journal entry, date, and amount that adds up to the exact figure on your report.",
        targetId: "card-proof",
        cursorX: 60,
        cursorY: 50,
        screenTitle: "Ledger Evidence · Sales Revenue",
        activeNav: "Reports & Statements",
        elements: [
          { id: "badge-ai", label: "Verified Ledger Math · AI Not Used", kind: "badge", tone: "success", x: 30, y: 15, w: 50 },
          { id: "card-proof", label: "Contributing Posted Entries", kind: "card", value: "JRN-000102 · INV-000012 · NGN 450,000 (click to open)", x: 30, y: 38, w: 65 },
        ],
      },
      {
        title: "Step 4 · Download PDF, Excel or CSV",
        actionLabel: "Click 'Export Management PDF'",
        plainTip:
          "Need to share statements with your accountant, bank, or directors? Export a clean Management Accounts PDF or Excel workbook in one click.",
        targetId: "btn-pdf",
        cursorX: 52,
        cursorY: 66,
        screenTitle: "Export Statements",
        activeNav: "Reports & Statements",
        elements: [
          { id: "btn-pdf", label: "Download Management PDF", kind: "button", tone: "primary", x: 30, y: 58, w: 35 },
          { id: "btn-xlsx", label: "Export Excel (.xlsx)", kind: "button", tone: "success", x: 68, y: 58, w: 27 },
        ],
        resultBanner: "Ready! Your audited PDF and Excel statements download immediately.",
      },
    ],
  },
  {
    id: "branding-login",
    title: "Change Your Company Logo & Login Screen",
    shortTitle: "Logo & Login Design",
    audience: "Administrators & Owners",
    duration: "4 quick steps",
    summary:
      "Update the logo shown in the sidebar and login page, and switch between Centered Card and Split Screen login designs.",
    relatedTopics: ["branding-login-setup"],
    screenHref: "/admin/settings",
    steps: [
      {
        title: "Step 1 · Open Admin Settings",
        actionLabel: "Open 'Company Profile & Branding'",
        plainTip:
          "Click Settings in the left sidebar. The first tab (Company Profile & Branding) holds both your Logo and Login Screen controls.",
        targetId: "nav-set",
        cursorX: 14,
        cursorY: 26,
        screenTitle: "Admin Settings",
        activeNav: "Settings",
        elements: [
          { id: "nav-set", label: "Settings", kind: "nav", x: 3, y: 20, w: 22 },
          { id: "card-brand", label: "Company Profile & Branding", kind: "card", value: "Site & Login Logo · Login Screen Layout & Theme", x: 30, y: 24, w: 65 },
        ],
      },
      {
        title: "Step 2 · Upload Site & Login Logo",
        actionLabel: "Choose logo image & click 'Upload Site Logo'",
        plainTip:
          "Select a crisp PNG, JPG, WebP, or SVG logo. Click Upload Site Logo to update both the sidebar and the Sign In page.",
        targetId: "btn-logo",
        cursorX: 74,
        cursorY: 68,
        screenTitle: "Site & Login Logo",
        activeNav: "Settings",
        elements: [
          { id: "in-logo", label: "Select Logo File", kind: "input", value: "company-logo.png (PNG/SVG)", x: 30, y: 22, w: 65 },
          { id: "btn-logo", label: "Upload Site Logo", kind: "button", tone: "primary", x: 56, y: 62, w: 38 },
        ],
      },
      {
        title: "Step 3 · Choose Login Layout & Theme",
        actionLabel: "Pick Centered Card or Split Screen",
        plainTip:
          "Choose Centered Executive Card (clean default) or Refined Split Screen, pick Light Slate / Deep Navy / Ocean theme, and edit welcome text.",
        targetId: "in-layout",
        cursorX: 46,
        cursorY: 32,
        screenTitle: "Login Screen Customization",
        activeNav: "Settings",
        elements: [
          { id: "in-layout", label: "Login Layout", kind: "input", value: "Centered Card (Recommended) / Split", x: 30, y: 18, w: 65 },
          { id: "in-theme", label: "Colour Theme", kind: "input", value: "Light Slate · Deep Navy · Ocean", x: 30, y: 48, w: 65 },
        ],
      },
      {
        title: "Step 4 · Save Changes",
        actionLabel: "Click 'Save Login Screen Settings'",
        plainTip:
          "Press Save Login Screen Settings. Your updated logo and login screen go live immediately across desktop and mobile.",
        targetId: "btn-save-brand",
        cursorX: 70,
        cursorY: 70,
        screenTitle: "Login Screen Ready",
        activeNav: "Settings",
        elements: [
          { id: "card-prev", label: "Live Branding Summary", kind: "card", value: "Custom Logo Active · Centered Card · Clean Footer", x: 30, y: 20, w: 65 },
          { id: "btn-save-brand", label: "Save Login Screen Settings", kind: "button", tone: "success", x: 50, y: 62, w: 45 },
        ],
        resultBanner: "Updated! Open /login in a private window anytime to preview.",
      },
    ],
  },
  {
    id: "two-factor-admin",
    title: "Manage Optional or Staff 2FA (Authenticator App)",
    shortTitle: "2FA Security",
    audience: "Administrators & Staff",
    duration: "4 quick steps",
    summary:
      "2FA starts disabled by default. Learn how an Admin can turn it ON or OFF, make it compulsory for non-admin staff, or reset a lost phone.",
    relatedTopics: ["two-factor-security", "account-security", "role-delegation"],
    screenHref: "/admin/settings",
    steps: [
      {
        title: "Step 1 · Open Settings → Account & Security",
        actionLabel: "Click 'Account & Security' tab",
        plainTip:
          "Open Settings and click the Account & Security tab. By default, Two-Factor Authentication is OFF so nobody is blocked.",
        targetId: "tab-sec",
        cursorX: 60,
        cursorY: 22,
        screenTitle: "Admin Settings",
        activeNav: "Settings",
        elements: [
          { id: "nav-s", label: "Settings", kind: "nav", x: 3, y: 20, w: 22 },
          { id: "tab-sec", label: "Account & Security", kind: "button", tone: "primary", x: 42, y: 15, w: 36 },
          { id: "badge-off", label: "2FA Status: Disabled (Default)", kind: "badge", tone: "neutral", x: 30, y: 45, w: 44 },
        ],
      },
      {
        title: "Step 2 · Toggle Company 2FA ON or OFF",
        actionLabel: "Tick checkboxes & click 'Save 2FA Policy'",
        plainTip:
          "Enable 2FA whenever you are ready. You can optionally require it for non-admin staff — Admins & Owners are always exempt from compulsory 2FA.",
        targetId: "btn-save-2fa",
        cursorX: 74,
        cursorY: 78,
        screenTitle: "Two-Factor Authentication Policy",
        activeNav: "Settings",
        elements: [
          { id: "chk-en", label: "Enable 2FA for this company", kind: "checkbox", checked: true, x: 30, y: 15, w: 65 },
          { id: "chk-req", label: "Compulsory for non-admin staff (Admins exempt)", kind: "checkbox", checked: true, x: 30, y: 43, w: 65 },
          { id: "btn-save-2fa", label: "Save 2FA Policy", kind: "button", tone: "primary", x: 58, y: 71, w: 36 },
        ],
      },
      {
        title: "Step 3 · Staff Scan Local QR Code in Profile",
        actionLabel: "Scan QR & enter 6-digit code",
        plainTip:
          "Staff open Profile, scan the offline QR code using free Google Authenticator or Authy, type the 6-digit code, and save their 8 recovery codes.",
        targetId: "btn-confirm-2fa",
        cursorX: 75,
        cursorY: 74,
        screenTitle: "Profile · Authenticator Setup",
        activeNav: "Profile",
        elements: [
          { id: "card-qr", label: "Offline QR Code (Local)", kind: "card", value: "[ QR ]  Key: JBSW-Y3DP-EHPK-3PXP", x: 30, y: 15, w: 65 },
          { id: "in-code", label: "6-Digit Code", kind: "input", value: "482 910", x: 30, y: 46, w: 32 },
          { id: "btn-confirm-2fa", label: "Confirm & Enable", kind: "button", tone: "success", x: 64, y: 66, w: 31 },
        ],
      },
      {
        title: "Step 4 · Require or Reset Per Staff in Users & Roles",
        actionLabel: "Use 'Require 2FA' or 'Reset 2FA'",
        plainTip:
          "In Users & Roles you can require 2FA for specific staff members, or click Reset 2FA if someone loses their phone. Turn company 2FA OFF anytime in Settings.",
        targetId: "btn-reset-2fa",
        cursorX: 78,
        cursorY: 64,
        screenTitle: "Users & Roles · 2FA Controls",
        activeNav: "Users & Roles",
        elements: [
          { id: "card-row1", label: "Company Owner", kind: "badge", tone: "neutral", x: 30, y: 18, w: 42 },
          { id: "card-row2", label: "Sales Staff · 2FA Active", kind: "badge", tone: "success", x: 30, y: 42, w: 36 },
          { id: "btn-reset-2fa", label: "Reset 2FA", kind: "button", tone: "warning", x: 69, y: 56, w: 26 },
        ],
        resultBanner: "Full control at $0 cost — stays disabled until you choose to enable it.",
      },
    ],
  },
];

interface PlayerProps {
  initialTutorialId?: string;
  compact?: boolean;
  allowedHrefs?: Set<string>;
}

export default function InteractiveTutorialPlayer({
  initialTutorialId,
  compact = false,
}: PlayerProps) {
  const [selectedId, setSelectedId] = useState<string>(
    initialTutorialId || VISUAL_TUTORIALS[0].id,
  );
  const [stepIndex, setStepIndex] = useState<number>(0);
  const [playing, setPlaying] = useState<boolean>(!compact);

  useEffect(() => {
    if (initialTutorialId && initialTutorialId !== selectedId) {
      setSelectedId(initialTutorialId);
      setStepIndex(0);
    }
  }, [initialTutorialId]);

  const tutorial =
    VISUAL_TUTORIALS.find((t) => t.id === selectedId) || VISUAL_TUTORIALS[0];
  const step = tutorial.steps[stepIndex] || tutorial.steps[0];

  useEffect(() => {
    if (!playing) return;
    if (
      typeof window !== "undefined" &&
      window.matchMedia?.("(prefers-reduced-motion: reduce)").matches
    ) {
      setPlaying(false);
      return;
    }
    const timer = window.setInterval(() => {
      setStepIndex((current) =>
        current + 1 < tutorial.steps.length ? current + 1 : 0,
      );
    }, 3800);
    return () => window.clearInterval(timer);
  }, [playing, tutorial.id, tutorial.steps.length]);

  const pickTutorial = (id: string) => {
    setSelectedId(id);
    setStepIndex(0);
    setPlaying(true);
  };

  const prevStep = () => {
    setPlaying(false);
    setStepIndex((c) => (c > 0 ? c - 1 : tutorial.steps.length - 1));
  };

  const nextStep = () => {
    setPlaying(false);
    setStepIndex((c) => (c + 1 < tutorial.steps.length ? c + 1 : 0));
  };

  return (
    <section
      className="tsl-anim-player"
      aria-label="Interactive visual walkthrough tutorial"
    >
      {!compact && (
        <div className="tsl-anim-tabs" role="tablist" aria-label="Choose a visual tutorial">
          {VISUAL_TUTORIALS.map((item) => (
            <button
              key={item.id}
              type="button"
              role="tab"
              aria-selected={item.id === tutorial.id}
              className={`tsl-anim-tab ${item.id === tutorial.id ? "is-active" : ""}`}
              onClick={() => pickTutorial(item.id)}
            >
              <Sparkles size={13} aria-hidden="true" />
              <span>{item.shortTitle}</span>
            </button>
          ))}
        </div>
      )}

      <div className="tsl-anim-header">
        <div>
          <div className="tsl-anim-meta">
            <span className="tsl-anim-pill">{tutorial.audience}</span>
            <span className="tsl-anim-pill tsl-anim-pill-muted">{tutorial.duration}</span>
          </div>
          <h3 className="tsl-anim-title">{tutorial.title}</h3>
          <p className="tsl-anim-sub">{tutorial.summary}</p>
        </div>
        <Link className="btn btn-secondary btn-sm" href={tutorial.screenHref}>
          Try this screen <ArrowRight size={14} aria-hidden="true" />
        </Link>
      </div>

      {/* Animated miniature interactive screen */}
      <div className="tsl-anim-stage" aria-live="polite">
        <div className="tsl-anim-chrome">
          <div className="tsl-anim-dots" aria-hidden="true">
            <span />
            <span />
            <span />
          </div>
          <div className="tsl-anim-url">TSL Business · {step.screenTitle}</div>
          <div className="tsl-anim-step-badge">
            Step {stepIndex + 1} / {tutorial.steps.length}
          </div>
        </div>

        <div className="tsl-anim-canvas">
          {/* Miniature sidebar */}
          <div className="tsl-anim-sidebar" aria-hidden="true">
            <div className="tsl-anim-brand-mini">TSL</div>
            {[
              "Dashboard",
              "Review Inbox",
              "Sales & Invoices",
              "Income & Expenses",
              "Reports & Statements",
              "Users & Roles",
              "Settings",
              "Profile",
            ].map((nav) => (
              <div
                key={nav}
                className={`tsl-anim-nav-item ${
                  step.activeNav === nav ? "is-current" : ""
                }`}
              >
                {nav}
              </div>
            ))}
          </div>

          {/* Interactive elements */}
          {step.elements.map((el) => {
            const isTarget = el.id === step.targetId;
            return (
              <div
                key={`${tutorial.id}-${stepIndex}-${el.id}`}
                className={`tsl-anim-el tsl-anim-el-${el.kind} ${
                  el.tone ? `tone-${el.tone}` : ""
                } ${isTarget ? "is-target" : ""}`}
                style={{
                  left: `${el.x}%`,
                  top: `${el.y}%`,
                  width: `${el.w}%`,
                }}
              >
                {el.kind === "checkbox" ? (
                  <div className="tsl-anim-check-row">
                    <span className={`tsl-anim-box ${el.checked ? "is-checked" : ""}`}>
                      {el.checked ? "✓" : ""}
                    </span>
                    <span>{el.label}</span>
                  </div>
                ) : el.kind === "input" || el.kind === "card" ? (
                  <>
                    <div className="tsl-anim-el-label">{el.label}</div>
                    {el.value && <div className="tsl-anim-el-val">{el.value}</div>}
                  </>
                ) : (
                  <span>{el.label}</span>
                )}
              </div>
            );
          })}

          {/* Animated gliding cursor + click ripple */}
          <div
            className="tsl-anim-cursor"
            style={{
              left: `${step.cursorX}%`,
              top: `${step.cursorY}%`,
            }}
            aria-hidden="true"
          >
            <span className="tsl-anim-ripple" />
            <span className="tsl-anim-pointer">
              <MousePointerClick size={20} />
            </span>
            <span className="tsl-anim-callout">{step.actionLabel}</span>
          </div>

          {step.resultBanner && (
            <div className="tsl-anim-result">
              <CheckCircle2 size={15} aria-hidden="true" />
              <span>{step.resultBanner}</span>
            </div>
          )}
        </div>
      </div>

      {/* Plain-English Novice Explanation + Controls */}
      <div className="tsl-anim-caption">
        <div className="tsl-anim-caption-text">
          <strong>{step.title}:</strong> {step.plainTip}
        </div>
        <div className="tsl-anim-controls">
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            onClick={() => setPlaying((p) => !p)}
          >
            {playing ? (
              <>
                <Pause size={14} aria-hidden="true" /> Pause
              </>
            ) : (
              <>
                <Play size={14} aria-hidden="true" /> Play Demo
              </>
            )}
          </button>
          <button
            type="button"
            className="btn btn-outline btn-sm"
            onClick={prevStep}
            aria-label="Previous step"
          >
            <ChevronLeft size={14} aria-hidden="true" /> Prev
          </button>
          <button
            type="button"
            className="btn btn-outline btn-sm"
            onClick={nextStep}
            aria-label="Next step"
          >
            Next <ChevronRight size={14} aria-hidden="true" />
          </button>
          <button
            type="button"
            className="btn btn-outline btn-sm"
            onClick={() => {
              setStepIndex(0);
              setPlaying(true);
            }}
            aria-label="Restart tutorial"
          >
            <RotateCcw size={14} aria-hidden="true" />
          </button>
        </div>
      </div>

      <div className="tsl-anim-step-dots" role="tablist" aria-label="Tutorial steps">
        {tutorial.steps.map((s, idx) => (
          <button
            key={s.title}
            type="button"
            role="tab"
            aria-selected={idx === stepIndex}
            className={`tsl-anim-dot ${idx === stepIndex ? "is-active" : ""}`}
            onClick={() => {
              setPlaying(false);
              setStepIndex(idx);
            }}
          >
            <span>{idx + 1}</span>
            <small>{s.actionLabel}</small>
          </button>
        ))}
      </div>
    </section>
  );
}
