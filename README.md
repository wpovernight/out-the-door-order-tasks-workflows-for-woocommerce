# Out the Door – Order Tasks & Workflows for WooCommerce

A WordPress plugin that extends WooCommerce's order management with advanced features, such as a task system, custom order statuses, and a modern admin UI.

## Requirements

- PHP 8.1+
- WordPress 6.7+
- WooCommerce 8.2+

## Development

```bash
# PHP dependencies
composer install

# Frontend (React + TypeScript)
npm install
npm run dev      # watch mode
npm run build    # production build
```

### WP-CLI

The plugin registers commands under the `wp otd` namespace:

```bash
wp otd install              # Install DB tables and default data
wp otd tasks generate       # Generate sample tasks (dev/testing)
wp otd tasks remove         # Remove all tasks and their field values
wp otd fulfillments clear   # Remove all fulfillment data
wp otd options clear        # Remove all plugin wp_options entries
```

`wp otd build` builds the distributable plugin from a commit, tag or version (`--ref=1.0.0` builds the `v1.0.0` tag) into an empty folder, or empties an existing one first with `--clean`. `--ref` is fetched from origin and built as it is there now (`--ref=main` builds origin's `main`; no `--ref` builds origin's default branch; a commit needs its full hash), whatever branch you're on and whatever your local tags say; no local tag or branch is read or changed, and the build stops if origin can't be reached or has no such ref. Pass `--no-fetch` to build only from what is already in your local repository. Fetching needs git 2.29 or later (2.36 or later for a commit hash).

```bash
wp otd build [<destination>] [--ref=<ref>] [--no-fetch] [--skip-pot] [--clean]   # destination defaults to dist/<text-domain>/; --clean empties it first
```

## License

GPLv3 — see [LICENSE](https://www.gnu.org/licenses/gpl-3.0.html).