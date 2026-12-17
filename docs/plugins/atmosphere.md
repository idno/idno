# Atmosphere

The Atmosphere plugin saves what members publish on your site to their own accounts on the Atmosphere: the
network of apps built on the AT Protocol, of which Bluesky is the best known. Posts become
[standard.site](https://standard.site) records in the member's account, so readers such as Leaflet and Frontpage
can find them. The posts stay on your site; syncing only makes them easier to discover.

The plugin used to be called StandardSiteSync. A site that had it switched on has Atmosphere switched on after
the upgrade.

## Turning it on for the site

Switch on the **Atmosphere** plugin on the Plugins page of the administration, then open **Atmosphere** in the
administration menu and turn on **Sync members' posts to the Atmosphere**. Nothing is synced until a member
connects their own account. A site that is private (visitors must sign in) never syncs anything.

## Connecting your account

Open **Account settings**, then **Atmosphere**. Enter the handle of your AT Protocol account (for most people,
their Bluesky handle, such as `yourname.bsky.social`) and choose **Connect**. You are taken to your own server to
approve the connection, and brought back here. From then on, each post you publish or change is saved to your
account. Choose **Disconnect** to stop.

If you already have posts, **Sync all my posts** sends them too. Posts that are already in your account are skipped,
so it is safe to run it again.

## When the connection stops working

If the site cannot save a post to your account, the Atmosphere page in your account settings says so. When the
connection has expired, nothing you publish is synced until you disconnect and connect again; then **Sync all my
posts** sends what was missed.
