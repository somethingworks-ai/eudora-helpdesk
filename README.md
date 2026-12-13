# Eudora — WhatsApp AI Helpdesk

A real-world AI helpdesk system built using WordPress, n8n, PostgreSQL, OpenClaw, Mattermost, WhatsApp Business API and AWS S3.

This repository contains the reference implementation accompanying the original article published on [Something Works](https://somethingworks.ai/).

The backend is WordPress. Seriously.

## Original Article

- [English — I Built an AI Helpdesk for WhatsApp. The Backend Is WordPress. Seriously.](https://somethingworks.ai/en/whatsapp-ai-helpdesk-wordpress/)
- [繁體中文 — 我用 WordPress 打造 WhatsApp AI 客服系統](https://somethingworks.ai/zh-hant/whatsapp-ai-helpdesk-wordpress-zh/)

## Technology Stack

| Technology | Purpose |
|---|---|
| WordPress | Helpdesk and ticket management |
| PostgreSQL | Messages and conversation history |
| n8n | Workflow automation |
| OpenClaw | AI agent |
| Mattermost | Internal team communication |
| WhatsApp Business API | Customer communication |
| AWS S3 | Private attachment storage |

## Repository Structure

- `/img` — Article images and architecture diagrams
- `/resources/wordpress` — ACF, WPCode and custom WordPress plugin
- `/resources/n8n` — Workflow configurations
- `/resources/postgresql` — Database schema
- `/resources/openclaw` — Agent configuration and custom plugin
- `/resources/whatsapp` — WhatsApp message templates
- `/resources/mattermost` — Mattermost configuration
- `/resources/aws` — AWS S3 configuration

## Setup Order

1. Create the PostgreSQL database and restore the schema.
2. Configure WordPress, ACF, WPCode and the Bridge.
3. Configure private S3 storage.
4. Configure the OpenClaw workspace and plugin.
5. Configure Mattermost and WhatsApp.
6. Import the n8n workflows, replace placeholders, bind credentials and test.

See each resources subdirectory for further details.

Production credentials and customer records are not included in the resource package.

## Known Limitations

This is the original implementation with sensitive configuration replaced, not a production-hardened software product.

No bug fixes or refactoring were undertaken specifically for this release.

Review AI output validation, access control, duplicate routes, concurrent processing, idempotency, attachment scheduling, delivery tracking and runtime isolation before deploying the system in a production environment.

The setup examples are provided as guidance, not as a tested installer.

## Licence

Copyright (c) 2026 Breezlab Pte. Ltd.

Original, independently developed code in this repository is released under the [MIT License](LICENSE).

WordPress-derived components and third-party dependencies remain subject to their respective licences.

You are welcome to use, modify and adapt the original code for personal or commercial projects, subject to the applicable licence terms.

The software is provided "as is", without warranty of any kind.

## About Something Works

Something Works is a collection of practical engineering projects, technical experiments and real-world implementations.

Not everything is perfect. But something works.

Website: https://somethingworks.ai/
