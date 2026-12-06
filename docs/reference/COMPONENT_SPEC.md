# TSL Business - Component Specification

## Global Components
- AppShell: sidebar, topbar, content canvas, mobile bottom nav.
- CompanySwitcher: company + fiscal context, permission-aware.
- GlobalSearch / CommandPalette.
- NotificationCentre.
- ProfileDropdown.
- QuickActionMenu.

## Financial Components
- MoneyValue: currency-aware, negative-state formatting, privacy masking option.
- KPI Card: value, period comparison, source/drill-down.
- FinancialTable: sortable/filterable, sticky totals, export, column presets.
- JournalGrid: debit/credit validation and balancing status.
- TrialBalanceTable.
- AgingBucketBar.
- ReconciliationMatchCard.
- AccountPicker.
- TaxCodePicker.
- PeriodPicker.
- CurrencyRateField.

## Workflow Components
- StatusBadge.
- ApprovalStepper.
- PostingPreview.
- ConfirmationDialog.
- ReversalDialog.
- AuditTimeline.
- AttachmentPanel.
- SourceEvidenceViewer.
- ProvenanceChip.
- DataQualityBadge.

## Migration Components
- MultiFileDropzone.
- SourceDetector.
- PeriodDetector.
- StatementClassifier.
- AccountMappingGrid.
- ValidationIssuePanel.
- SourceVsImportedReconciliation.
- MigrationCertificateViewer.

## Report Components
- ReportTemplateCard.
- ReportSectionNavigator.
- ReportCanvas.
- BrandingPanel.
- ChartPicker.
- ReportDNAImporter.
- ExportFormatPicker.

## AI Components
- AIStatusIndicator.
- AIChatPanel.
- SuggestionCard.
- AgentActionPreview.
- AgentPermissionBadge.
- ApprovalRequiredBanner.
- AIActivityTimeline.
- CostRoutingSummary.

## Form Behavior
- draft autosave where safe;
- explicit Save/Post distinction;
- destructive actions never share visual priority with Save;
- financial posting uses review/preview before final commit;
- keyboard shortcuts may exist but must not bypass confirmations.
