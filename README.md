# Laravel Carve

[![CI](https://github.com/markup-carve/laravel-carve/actions/workflows/ci.yml/badge.svg)](https://github.com/markup-carve/laravel-carve/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/packagist/php-v/markup-carve/laravel-carve)](https://packagist.org/packages/markup-carve/laravel-carve)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg)](https://phpstan.org/)
[![License](https://img.shields.io/packagist/l/markup-carve/laravel-carve)](LICENSE)
[![Packagist](https://img.shields.io/packagist/v/markup-carve/laravel-carve)](https://packagist.org/packages/markup-carve/laravel-carve)
[![Downloads](https://img.shields.io/packagist/dt/markup-carve/laravel-carve)](https://packagist.org/packages/markup-carve/laravel-carve)

Laravel Carve gives Laravel developers Carve rendering, validation, imports, casts, and caching. See the [Laravel Carve documentation](https://markup-carve.github.io/laravel-carve/) for guides and options.

**[View the live demo →](https://markup-carve.github.io/laravel-carve-demo/)**

## Install

```sh
composer require markup-carve/laravel-carve:^0.2
```

Requires PHP 8.2 or newer, the DOM extension, and Laravel 11, 12, or 13. Markdown import also requires `league/commonmark` 2.10.10 or newer (`composer require league/commonmark`).

## Usage

Render Carve source in a Blade view:

```blade
@carve('Hello *world*!')
```

## Documentation

- [Laravel Carve documentation](https://markup-carve.github.io/laravel-carve/)
- [Carve documentation](https://markup-carve.github.io/carve/)
- [Migration guide](https://markup-carve.github.io/laravel-carve/guide/migration)
- [Markdown import guide](https://markup-carve.github.io/laravel-carve/guide/authoring)
- [Lint rules](https://markup-carve.github.io/laravel-carve/guide/lint)

## License

[MIT](LICENSE)
