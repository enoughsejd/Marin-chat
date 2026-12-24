# Marin Chat

WordPress-plugin for private one-to-one messaging. Group chat is explicitly out of scope.

## CI

GitHub Actions workflow: `.github/workflows/ci.yml`

On plugin source changes it runs PHP syntax checks, JavaScript tests, a WordPress install/activation smoke test, and creates an installable ZIP artifact named `marin-chat-wordpress-zip`.

## Expected repository layout

The plugin source must live at repository root:

- `marin-chat.php`
- `inc/`
- `lib/`
- `assets/`
- `tests/`
- `tools/`

The repository currently contains only CI/bootstrap files. Import the reviewed plugin source at the root before running the workflow; CI intentionally does not report success without `marin-chat.php`.

## Security scope

One-to-one conversations only. Post-quantum support remains disabled until its provider, test vectors, integration, and security review are complete. Do not describe E2EE as production-verified until the Alice/Bob browser integration test passes.
