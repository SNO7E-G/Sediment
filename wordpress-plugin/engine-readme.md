# The analyzer inside the Sediment plugin

This folder is copied here when the plugin is packaged. Nothing in it is
minified or obfuscated, and it is only loaded while an administrator is
scanning the site.

- `sediment/` is the Sediment analyzer, from `src/` in
  <https://github.com/SNO7E-G/Sediment>. GPL-2.0-or-later.
- `php-parser/` is Nikita Popov's PHP-Parser, from
  <https://github.com/nikic/PHP-Parser>, with its namespace changed from
  `PhpParser` to `Sediment\Vendor\PhpParser` so it cannot clash with a copy
  another plugin brings. BSD-3-Clause; see `php-parser/LICENSE`.

To build it yourself from the repository:

    composer install
    php bin/build-wordpress-plugin.php

The finished plugin is written to `build/wordpress/sediment`.
