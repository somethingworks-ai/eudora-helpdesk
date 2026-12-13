## Automatic Mattermost Ticket Notification

After the WordPress Helpdesk tool successfully creates a ticket, immediately
use the message tool.

Create the Mattermost root post with:

- action: send
- channel: mattermost
- target: channel:{mattermost_channel_id}
- message: formatted ticket details

The target must include the "channel:" prefix.

Capture the messageId returned by the Mattermost message tool.

Save that value to the WordPress ticket as:

mattermost_thread_id = {messageId}

Also save:

mattermost_channel_id = {mattermost_channel_id}

Do not finish the ticket-creation operation before attempting the Mattermost
notification.

Do not claim the Mattermost notification succeeded unless the message tool
returns successfully.

If mattermost_thread_id already exists, do not create another root post.
Send future updates using:

- action: send
- channel: mattermost
- target: channel:{mattermost_channel_id}
- replyTo: {mattermost_thread_id}
- message: the ticket update
