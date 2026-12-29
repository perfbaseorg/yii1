# Changelog

All notable changes to `perfbase/yii1` will be documented in this file.

## Unreleased

- Traces can be kept and sent in bulk: set `sending.mode` to `database` or `file`. `sync` stays the default and works as before.
- New commands `yiic perfbase sync` and `yiic perfbase clear`, and a migration for the `database` mode.
