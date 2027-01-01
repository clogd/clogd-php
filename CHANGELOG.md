# Changelog

All notable changes to `clogd/core` and `clogd/extended` are listed here. The packages follow
[Semantic Versioning](https://semver.org/); before 1.0.0 a minor version may break the API.

## [Unreleased]

### Changed

- Faster: directives without brackets or quotes are scanned in one step, and `allows()` and
    `mayAllow()` check levels inline. On the clogd-bench scenarios with OPcache, `allows()` and
    `mayAllow()` take about half the time, and loading a typical configuration about 45% less.

## [0.1.0] - 2026-12-30

First release, implementing [CLOGD 0.2](https://clogd.github.io/spec/0.2/).

### Added

- `clogd/core`: the Core profile. Sinks from `LOG_SINKS`, `LOG` and contexts; levels per channel
    with globs, level ranges, groups and the channel hierarchy; vetoes; sink options, secret
    options and sink families; configuration exports; Throw, Block and Drop on errors. Passes the
    Core conformance vectors. No dependencies.
- `clogd/extended`: the Fields, Patterns and Spans profiles (`Profiles::all()`), with the
    RE2-compatible regex subset by default and PCRE as an opt-in dialect. Passes every conformance
    vector.

[Unreleased]: https://github.com/clogd/clogd-php/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/clogd/clogd-php/releases/tag/v0.1.0
