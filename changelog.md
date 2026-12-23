# Change Log - Grafite Cache
All notable changes to this project will be documented in this file.
This project adheres to [Semantic Versioning](http://semver.org/).
----

## [v1.5.1] - 2026-12-23

### Fix
- require patched pint and phpunit releases

### Docs
- add worker capacity guidance

## [v1.5.0] - 2026-12-08

### Chore
- add multi-process SQLite cache load test

### Fix
- treat empty forgetLike query as no-op
- chunk bulk cache operations below SQLite bind limit
- correct tag matching and many result ordering

### Feature
- add prefix invalidation and chunked forget-like command

### Build
- update phpunit/phpunit to ^11.0
- drop Laravel 11 and Orchestra Testbench 9 support

## [v1.4.0] - 2026-11-17

### Docs
- document multi-worker SQLite configuration

### Ci
- run tests on PHP 8.3 and 8.4

### Test(cache)
- cover connection config and concurrency behavior

### Feat(cache)
- centralize connection config and concurrency settings

## [v1.3.1] - 2026-10-16

### Fix
- issue with db creation path

## [v1.3.0] - 2026-04-07

### Feature
- version updates

### Chore
- update readme

## [v1.2.0] - 2025-06-25

### Feature
- ability to support tags

## [v1.1.3] - 2025-06-10

### Fix
- sorting out issue with encryption
- issue with decryption

## [v1.1.2] - 2025-05-31

### Fix
- change due to renaming

### Chore
- update readme & tests

## [v1.1.1] - 2025-05-29

### Refactor
- better naming

## [v1.1.0] - 2025-05-28

### Refactor
- improvements to naming convention

### Chore
- removed comment

## [v1.0.4] - 2025-05-05

### Chore
-  version bumps
- because of banner being incorrect

### Feature
-  added purge cache locks table

## [v1.0.3] - 2025-02-20

### Fixed
- Issue with tests

## [v1.0.2] - 2025-02-20

### Added
- Create cache_locks table

## [v1.0.1] - 2025-01-28

### Fixed
- Minor issue when creating a new sqlite file

## [v1.0.0] - 2024-11-15

### Changed
- Initial release
