# Portfolios

Portfolios let each member collect their own posts into named lists: their best videos, a series of
articles, the work from one project. A portfolio is shown from the member's profile, with the posts in the
order the member chose.

The **Portfolios** plugin is switched on for a new site. On a site that already exists, switch it on from
the Plugins page of the administration.

## Making a portfolio

Choose **Portfolios** in the side menu (or the **Portfolios** button on your profile), then **New portfolio**.
Give it a name, add a description if you like, and decide who can see it:

- **Draft**: only you can see it. Everyone else gets a page that does not exist. A new portfolio starts as a draft.
- **Published**: anyone can see it, and it is listed on your profile.

You can publish and unpublish a portfolio, edit it or delete it from its own page. Deleting a portfolio does not
delete the posts in it. You can have up to 50 portfolios.

## Adding posts

Open the **More** menu on any of your own posts and choose **Add to portfolio**. Tick the portfolios the post
belongs in, or type a name to start a new one. On a portfolio's page you can move a post up or down and take it
out of the portfolio. A portfolio holds your own posts only, each once, and up to 500 of them.

## Who can do what

Only the member who made a portfolio can edit it, add posts to it or put them in order. An administrator can read
any portfolio (a draft too) and can delete one that breaks the site's rules, from its page; the posts in it stay
where they are. An administrator cannot rename or reorder someone else's portfolio.

## Who sees what

A published portfolio shows each visitor only the posts that visitor may read. A private post, a post only
members can see (to a visitor who has not signed in) or a post an administrator has taken down is not shown,
and is not counted in the number on the portfolio. When you delete a post it leaves every portfolio.

If a member is banned and their profile is hidden, their portfolios are hidden too.

Portfolios are not sent to other servers, and they are not posts, so they do not appear in the home stream.
Each portfolio's page marks up its posts with Microformats2 (`h-feed` and `h-entry`).

## Upgrading from 1.x

A site upgraded from 1.9 keeps its portfolios. The upgrade turns the list of posts in each portfolio into
the posts' record ids and keeps their order.
