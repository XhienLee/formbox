# Security

## Reporting a problem
Please report a vulnerability privately, not in a public issue. Use GitHub's "Report a vulnerability" button on this repository's Security tab, or email the address on the maintainer's GitHub profile. Include what you did and what you saw. You will get an answer within a few days.

## What it protects
Messages are only readable in the admin area behind a password and CSRF-protected forms. Form posts are limited per visitor and per size, and can be locked to your own websites. Everything shown is escaped and pages use a strict Content-Security-Policy. CSV exports neutralise spreadsheet formulas.

## What the server can see
Everything visitors type into your forms, in plain text in the database, until you delete it or retention removes it. Visitor addresses are stored only as a keyed hash for rate limits.

## Behind a proxy
Set `KIT_TRUSTED_PROXY` only to proxies you control or use. Anything else lets visitors fake their address. See the README.

## Honest limits
This is a small hobby project. It has had **no third-party security audit**, and there is no bug bounty. It is meant for small sites; run it on hosting you trust and keep PHP up to date.
