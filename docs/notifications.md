# Notifications

Syndication can send a message when a post is pushed or pulled. Two channels are built in: **Email** and **Slack**. Other plugins can add their own.

## Turning notifications on

1. Go to **Settings → Push Syndication**.
2. Open the **Notifications** section.
3. Tick **Enable Email notifications** or **Enable Slack notifications**.
4. Fill in the channel's details (below).
5. Under **Send for**, tick the events you want to hear about. A channel that has never been saved has every event ticked.
6. Save.

Notifications are sent after the change has been recorded. They are not sent for a push that a filter skipped, because nothing happened.

## Events

| Event | When it happens |
|-------|-----------------|
| Pushed a new post | A post was copied to a site for the first time. |
| Updated a pushed post | A remote copy was updated. |
| Deleted a pushed post | A remote copy was deleted. |
| Pulled a new post | A feed item became a new local post. |
| Updated a pulled post | A feed item updated an existing local post. |

A notification is sent whether the action succeeded or failed. The message includes the status and, for a failure, the error.

Each message carries the site name, post title, post type, transport and time, plus the remote ID for a deletion. Emails include a link to the local post.

## Email

Enter one address per line, or separate addresses with commas. Messages are sent with `wp_mail()` as HTML, so they use whichever mail setup your WordPress site has.

## Slack

Create an [incoming webhook](https://api.slack.com/messaging/webhooks) for the channel you want to post to, then paste its URL into **Incoming webhook URL**.

The webhook is a credential. It is encrypted before it is stored, and the field is write-only: a saved webhook is never shown again. Leave the field blank to keep the saved value; enter a new URL to replace it. Only valid HTTPS URLs are accepted.

Messages are posted to Slack as JSON with a short, formatted text body. Slack's usual rules for rate limits apply, so a large push can produce many messages in a short time.

## Failures and logs

A channel that fails is logged as an error against the site, with the status `notification_error`, and does not stop syndication or the other channels. See [Logs and failures](logs-and-failures.md) for how to read the log.

The same applies when a channel is enabled but not fully configured, for example Slack without a webhook.

Keep in mind that sending a Slack message means waiting for Slack's response. Every push or pull runs the enabled channels one after the other, which adds a little time to each event. Batching and retries are not part of this feature.

## Adding your own channel

Implement `Syndication_Notification_Channel`, then return your object from the `syndication_notification_channels` filter. The settings screen adds the enable checkbox and event checkboxes for you. See [Customizing Syndication](customizing.md#add-a-notification-channel) for an example and [Filters and actions](hooks.md) for the filter reference.

The channel receives a `Syndication_Notification_Event` with these getters:

| Getter | Meaning |
|--------|---------|
| `get_action()` | `push` or `pull`. |
| `get_operation()` | `new`, `edit` or `delete`. |
| `get_event_type()` | The event key, for example `push_new`. |
| `is_success()` | Whether the action succeeded. |
| `is_skipped()` | Whether the action was skipped. Skipped events are not sent. |
| `get_error()` | The error message for a failed action. |
| `get_site_id()` / `get_site_name()` | The site post on this install. |
| `get_post_id()` / `get_post_title()` / `get_post_type()` / `get_permalink()` | The local post. |
| `get_transport_type()` | The site's transport. |
| `get_external_id()` | The remote post ID for a deletion. |
| `get_timestamp()` | When the event was recorded. |
| `to_array()` | The same data as an array. |

`send()` returns a `Syndication_Notification_Result`. Use `Syndication_Notification_Result::success()` or `Syndication_Notification_Result::failure( $message )`. The error is logged, so it must not contain credentials. Returning `false` works too, if you do not need an error message.

Each channel also supplies its own settings fields:

- `render_settings( array $settings )` echoes the channel's fields. Use field names of the form `syndication_notifications[channels][<channel id>][<field>]`.
- `sanitize_settings( array $submitted, array $existing )` returns the channel's sanitized settings. The service adds `enabled` and `events` afterwards.
- `is_configured( array $settings )` reports whether the channel can send.

Values passed to `send()` are plain strings, so escape them for your output format, and never print a stored credential in a settings field.
