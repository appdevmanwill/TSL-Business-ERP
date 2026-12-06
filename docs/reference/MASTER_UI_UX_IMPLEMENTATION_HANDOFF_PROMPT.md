# TSL Business - UI/UX Implementation Handoff Prompt

You are implementing TSL Business from an approved UI/UX handoff.

## Authority
Use this order:
1. newest explicit owner instruction;
2. verified current project state;
3. this final UI/UX handoff package;
4. current product vision and audit;
5. older references.

## Non-negotiable
- Do not redesign or improvise the visual system during coding.
- Use the supplied screen inventory, design tokens, component specification and responsive rules.
- Rule-based accounting is authoritative and must operate without AI.
- AI is external through NTK AI Engine API and is optional.
- Laravel is the authoritative backend.
- UI permissions never replace server authorization.
- Preserve the approved split-screen auth, full profile, user/role management, menu manager, SMTP, PWA settings, light/dark mode and AI mode controls.

## Development UI Process
For every module:
1. implement shared design-system components first;
2. match approved desktop screen;
3. implement tablet/mobile behavior;
4. implement loading/empty/error/permission/offline states;
5. connect to real domain/API;
6. browser-test visually;
7. fix deviations;
8. document acceptance evidence.

## UX Safety
Financial posting, reversal, deletion, AI-agent writes, period close and permission changes require explicit safe UX and auditability.

Use `TSL_Business_Complete_UI_UX_Prototype.html` as the interactive screen map, not as production code.
