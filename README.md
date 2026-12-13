# Eudora — WhatsApp AI Helpdesk

Reference implementation accompanying the article on https://somethingworks.ai/. The backend is WordPress.

## Setup order
1. Create PostgreSQL database and restore the schema.
2. Configure WordPress, ACF, WPCode and the Bridge.
3. Configure private S3 storage.
4. Configure OpenClaw workspace and plugin.
5. Configure Mattermost and WhatsApp.
6. Import n8n workflows, replace placeholders, bind credentials and test.

See each resources subdirectory for details. No production database, credentials or screenshots are included.

## Known limitations
This is the original implementation with sensitive configuration replaced, not a production-hardened product. No bug fixes or refactoring were undertaken. Review AI output validation, access control, duplicate routes, concurrent processing, idempotency, attachment scheduling, delivery tracking and runtime isolation. Setup examples are guidance, not a tested installer.

## Licence
No new licence is assigned in this package; repository owner should confirm licensing before public distribution. Existing dependency notices remain applicable.
