=== Breezlab Helpdesk Bridge ===

Version: 0.4.1

This build validates private Amazon S3 connectivity and adds private attachments to Support Tickets and Support Replies.

Installation
------------
1. Upload the ZIP under WordPress Admin > Plugins > Add New Plugin > Upload Plugin.
2. Activate Breezlab Helpdesk Bridge.
3. Open Support Tickets > S3 Connection Test.
4. Click Run Private S3 Test.
5. Edit a Support Ticket, choose files in the Attachments box, and click Upload.

REST attachment upload
----------------------
POST /wp-json/breezlab-helpdesk/v1/tickets/{ticket-id-or-number}/attachments

Authenticate with a WordPress Application Password and send multipart/form-data.
Use the file field name files[] for one or more files. Responses contain private
attachment metadata only; the plugin never returns a public S3 object URL.

Reply attachment REST upload
----------------------------
POST /wp-json/breezlab-helpdesk/v1/tickets/{ticket-id-or-number}/replies/{reply-id}/attachments

Use the same authentication and multipart files[] field. The plugin verifies
that the reply belongs to the ticket before storing the objects under the
reply-specific S3 prefix.

Private attachment behaviour
----------------------------
- Objects are stored under tickets/{ticket-id}/ and never receive a public URL.
- Downloads pass through WordPress and require a logged-in user with permission to edit that ticket.
- Upload and delete operations use WordPress nonce and capability checks.
- File metadata records the original filename, MIME type, size, uploader and upload time.
- Maximum file size is 25 MB per file by default.

Reply integration
-----------------
Reply attachments are stored under tickets/{ticket-id}/replies/{reply-id}/. The companion WPCode reply snippet calls the plugin during the existing Add Reply request and displays secure links beneath the reply.

Required wp-config.php constants
--------------------------------
BREEZLAB_HELPDESK_S3_BUCKET
BREEZLAB_HELPDESK_S3_REGION
BREEZLAB_HELPDESK_S3_ACCESS_KEY
BREEZLAB_HELPDESK_S3_SECRET_KEY

The plugin never displays the credential values.
