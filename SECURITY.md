# Security Policy

Thank you for helping keep Idno and the people who use it safe.

## Supported versions

| Version | Security fixes |
| ------- | -------------- |
| 2.x     | Yes |
| 1.9.x   | For six months after the release of 2.0 |
| Older   | No |

If you run an older version, please upgrade before reporting: the problem may already be fixed.

## Reporting a vulnerability

Please do not open a public issue or pull request for a security problem.

Report it privately through GitHub: go to the
[Security tab](https://github.com/idno/idno/security/advisories/new) of this repository and choose
"Report a vulnerability". That opens a private conversation with the maintainers.

If you cannot use GitHub, email security@idno.co instead.

A good report says:

- which version of Idno you tested, and on which database
- what an attacker could do, and what access they need to do it
- the steps to reproduce it

## What to expect

Idno is maintained by volunteers. We aim to acknowledge a report within 7 days.

We will work with you on a fix, release it, and then publish a security advisory. We are glad to
credit you in the advisory; tell us if you would rather stay anonymous. We ask that you keep the
details private until the fix is released. If 90 days pass without one, you are free to publish.

There is no bug bounty.

## Out of scope

- Plugins and themes that are not bundled with Idno. Please report those to their authors.
- Problems that come from how a particular server is set up, not from Idno itself.
- Anything that needs an administrator account to carry out: administrators are trusted with the
  whole site.
