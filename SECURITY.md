# Security policy

formsift parses untrusted form input, so a bug that lets one request use a lot of CPU or memory,
write outside `state_dir`, or inject mail headers in the example handler counts as a security
issue. A spam message that gets through does not: open a normal issue for that.

Please report privately, not in a public issue: use the **Report a vulnerability** button on
this repository's Security tab.

I aim to reply within 3 working days and to ship a fix, or a clear workaround, within 14 days
of confirming the problem. Only the latest release is supported.
