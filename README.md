# michaelrill.xyz

The WordPress theme for [michaelrill.xyz](https://www.michaelrill.xyz): a minimal classic theme with Manrope typography, a two-column post layout and a dark mode.

## What's in it

- **Blog feed and posts**: title, date and reading time on the left, the post on the right.
- **Archive page** (`page-archive.php`): every post grouped by year, filterable by category.
- **Email signup** at the end of each post, using Jetpack's Subscribe block.
- **Social share cards** (`inc/social-image.php`): a 1200×630 image per post with a pull quote, drawn when the post is saved and used as the link preview on Mastodon, Bluesky and elsewhere. Set the quote in the post editor's "Social image" box; redraw all cards under **Tools → Social images**.
- **Editor styles** (`editor-style.css`): the block editor shows posts in the same fonts and styles as the site.

Requires WordPress 6.0+, PHP 8.0+ and, for the share cards, PHP's GD extension with FreeType.

## Layout

```
michaelrill/          the theme (deployed to wp-content/themes/michaelrill)
  import/             WordPress export and drafts, never deployed
.github/workflows/    deploy workflow
SPEC.md               notes from the original rebuild (the tile homepage it describes was later removed)
```

## Deploying

Every push to the `claude/rebuild-wordpress-theme-Auvqr` branch uploads the theme to the server over SFTP (`.github/workflows/deploy.yml`). The workflow needs these repository secrets: `SFTP_HOST`, `SFTP_PORT`, `SFTP_USERNAME`, `SFTP_PASSWORD` (or `SFTP_PRIVATE_KEY`) and `REMOTE_PATH`, which must point to the server's `wp-content/themes` folder.

Things to know:

- **Deploys never delete files.** A file removed here stays on the server until you delete it there.
- **`import/` is excluded** from the upload, because it holds the site's full export and unpublished drafts.
- **The host caches `style.css`.** Bump `Version:` in its header with every CSS change, and purge the host's cache if a change doesn't show.

## Editing styles

The writing styles (text, headings, links, quotes) exist twice: in `style.css` for the site and in `editor-style.css` for the editor. Change both together.
