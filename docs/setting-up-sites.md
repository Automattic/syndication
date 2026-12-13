# Setting up sites

Every place Syndication pushes to or pulls from is a **site**. Sites live under **Sites** in the admin, and you group them into **site groups**. You push a post to site groups, not to individual sites, and you schedule pulls by site group.

Managing sites needs the capability set by the `syn_syndicate_cap` filter, which is `manage_options` by default. See [Security and credentials](security.md#who-can-do-what).

## Add a site

1. Go to **Sites → Add Site** and give the site a title. The title is only for you; it's shown in the sites list and in the logs.
2. Under **Select a transport type**, choose how to connect. Changing the transport reloads the form with that transport's fields, so choose it first.
3. Fill in the transport's fields, described below.
4. In the **Site Groups** box, tick the site groups the site belongs to. To create a site group, go to **Sites → Site Groups**.
5. In the **Site Status** box, set the status to **Enabled**, then choose **Add Site**.

When you save, the plugin tests the connection:

- If the test passes, you'll see **Connection Successful!** and the site keeps the status you chose.
- If it fails, you'll see why (for an XML-RPC site, for example, a wrong username or password, or XML-RPC switched off on the other site) and the site is saved as **Disabled**. Fix the settings and save again.

Only enabled sites are pushed to or pulled from. The **Sites** list shows each site's transport, site groups and status.

## Transports

| Transport | Direction | Use it for |
| --- | --- | --- |
| [WordPress XML-RPC](#wordpress-xml-rpc) | Push | Self-hosted WordPress sites, including other sites on the same multisite network. |
| [WordPress REST API](#wordpress-rest-api) | Push | Self-hosted WordPress sites, through the REST API built into WordPress. |
| [WordPress.com REST](#wordpresscom-rest) | Push | Sites hosted on WordPress.com. |
| [RSS](#rss) | Pull | Any RSS or Atom feed. |
| [XML](#xml) | Pull | Any other XML feed, mapped onto posts with XPath. |

What each push transport sends is described in [Pushing posts](pushing.md#what-gets-sent), and how each pull transport turns feed items into posts in [Pulling feeds](pulling.md).

### WordPress XML-RPC

Pushes posts to another WordPress site through its XML-RPC endpoint.

- **Enter a valid site URL:** the other site's address, such as `https://example.com`. The plugin adds `/xmlrpc.php` itself. An invalid URL isn't saved, and the site keeps its previous settings.
- **Enter Username** and **Enter Password:** an account on the other site. Use an [application password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/) rather than the account's own password. If the account uses two-factor authentication, an application password is the only kind that works. The password is stored encrypted, and the field is left blank when you edit the site: leave it blank to keep the saved password.

The account needs to be able to create and publish posts of the types you push, and `manage_categories` to create categories and tags that don't exist there yet. To push password-protected posts it needs `publish_posts`, and to push featured images and galleries it needs `upload_files`.

XML-RPC must be switched on at the other site. WordPress has it on by default, but some hosts and security plugins turn it off. Featured images and galleries also need Syndication active on the other site, because they're sent through methods the plugin adds there.

The connection test logs in and asks for the site's post types, so it checks the address, the credentials and that XML-RPC is on.

Requests go through `wp_safe_remote_post()`, so a site on a private network address or an unusual port is refused unless you allow it. See [Security and credentials](security.md#outbound-requests).

### WordPress REST API

Pushes posts to another WordPress site through its REST API (`/wp-json/wp/v2`). Nothing needs to be installed on the other site.

- **Enter a valid site URL:** the other site's address, such as `https://example.com`. The plugin adds `/wp-json/wp/v2/` itself. An invalid URL isn't saved, and the site keeps its previous settings.
- **Enter Username** and **Enter Application Password:** an account on the other site, and an [application password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/) created for it under **Users → Profile** there. The account's own password doesn't work. The password is stored encrypted, and the field is left blank when you edit the site: leave it blank to keep the saved password. If you change the address to another host, enter the password again: the saved one is dropped, so it's never sent to the new host.

The address must start with `https://`, so the password is never sent in plain text: a plain `http://` address isn't saved, and pushes to one fail. For a development site, the [`syndication_core_rest_allow_http`](hooks.md#syndication_core_rest_allow_http) filter allows plain HTTP. Use the site's exact address: redirects aren't followed, because they could pass the password on, so a push to an address that redirects (for example from `example.com` to `www.example.com`) fails. WordPress also only offers application passwords on the other site when it's served over HTTPS, unless it's a local development site. The other site also needs pretty permalinks, so that `/wp-json/` works, and must not have the REST API blocked by a security plugin.

The account needs to be able to create and publish posts of the types you push, and `manage_categories` to create categories and tags that don't exist there yet.

The connection test asks the other site who the account is, so it checks the address, the credentials and that the REST API answers.

Requests go through `wp_safe_remote_request()`, so a site on a private network address or an unusual port is refused unless you allow it. See [Security and credentials](security.md#outbound-requests).

### WordPress.com REST

Pushes posts to a WordPress.com site through the WordPress.com REST API (v1).

- **Enter API Token:** an OAuth access token for the site. Stored encrypted, and left blank when you edit the site: leave it blank to keep the saved token.
- **Enter Blog ID:** the WordPress.com site ID.
- **Enter a valid Blog URL:** the site's address. It's stored for reference; the API calls use the blog ID.

To get a token and blog ID:

1. Create an application at [developer.wordpress.com/apps/new](https://developer.wordpress.com/apps/new/). For its redirect URL, use the address shown under **API Token Configuration** on **Settings → Push Syndication**.
2. On that settings screen, enter the application's client ID and client secret, and save. The secret is stored encrypted.
3. Choose **Authorize**, sign in to WordPress.com if asked, and choose the site to authorize.
4. You're returned to the settings screen, which shows the access token, blog ID and blog URL. Copy them into the site's fields. The settings screen doesn't store the token itself.

The connection test checks that the token is valid. It doesn't check that the token can write to the blog ID you entered, so check the blog ID carefully.

### RSS

Pulls items from an RSS or Atom feed.

- **Enter feed URL:** the feed's address.
- **Select post type:** the post type pulled items become. Only post types an editor could create are offered: posts, pages and custom post types with an admin screen.
- **Select post status**, **Select comment status** and **Select ping status:** applied to every pulled post.
- **Select category status:** whether to import the feed's categories as categories.

The connection test fetches and parses the feed, as a pull would.

### XML

Pulls items from any XML feed. You describe where each post is in the feed, and which element holds each field, with XPath. The fields are described in [Pulling feeds](pulling.md#mapping-an-xml-feed).

The connection test fetches the feed and checks that it parses as XML. It doesn't check your XPath mappings: run a pull and check the [logs](logs-and-failures.md) for that.

## Site groups

A site group is a named set of sites. A site can be in several site groups, and site groups can be nested: a site group includes the sites in its child site groups, so pushing to or pulling a parent site group also covers its children.

- When you edit a post, the **Syndicate** box lists every site group. The post is pushed to every enabled site in the site groups you tick. See [Pushing posts](pushing.md).
- On **Settings → Push Syndication**, the **Site Groups** section chooses which site groups are pulled on a schedule. See [Pulling feeds](pulling.md).

Site groups can mix transports, but keep push sites and pull sites in separate site groups: pushing to a feed site logs an error for every push, and pulling from an XML-RPC site finds nothing.

Creating, editing and deleting site groups needs `manage_categories`, as for categories.

## Turn a site off

To stop pushing to or pulling from a site without deleting it, edit it and set **Status** to **Disabled**. Its remote copies and pulled posts are left as they are.

A pull site can also be disabled automatically after repeated failures. See [Logs and failures](logs-and-failures.md#disabling-failing-sites).

Copies of your posts on a disabled push site aren't deleted when you delete the posts or untick the site group it's in.

Deleting a site doesn't delete anything on the other site, or any posts already pulled from it.
