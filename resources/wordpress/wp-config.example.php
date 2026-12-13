<?php
// Add to your own wp-config.php before the stop-editing line. Do not publish real values.
define('BREEZLAB_PG_HOST', 'localhost');
define('BREEZLAB_PG_PORT', '5432');
define('BREEZLAB_PG_DATABASE', 'helpdesk');
define('BREEZLAB_PG_USER', 'REPLACE_DB_USER');
define('BREEZLAB_PG_PASSWORD', 'REPLACE_DB_PASSWORD');
define('BREEZLAB_PG_SSLMODE', 'require');
define('BREEZLAB_HELPDESK_S3_BUCKET', 'REPLACE_BUCKET');
define('BREEZLAB_HELPDESK_S3_REGION', 'REPLACE_REGION');
define('BREEZLAB_HELPDESK_S3_ACCESS_KEY', 'REPLACE_ACCESS_KEY');
define('BREEZLAB_HELPDESK_S3_SECRET_KEY', 'REPLACE_SECRET_KEY');
define('BREEZLAB_EXTERNAL_ATTACHMENT_SECRET', 'REPLACE_RANDOM_SIGNING_SECRET');
define('BREEZLAB_EXTERNAL_REPLY_WEBHOOK_KEY', 'REPLACE_WEBHOOK_KEY');
define('BREEZLAB_EXTERNAL_REPLY_WEBHOOK_URL', 'https://n8n.example.com/webhook/helpdesk-external-reply');
