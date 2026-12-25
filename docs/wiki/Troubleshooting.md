One entry per symptom, as you meet it: the message or behavior, its cause, and the fix.

- [A symptom as the reader meets it](#a-symptom-as-the-reader-meets-it)
- [An import fails because the file is not served from a public address](#an-import-fails-because-the-file-is-not-served-from-a-public-address)
- [Fixed](#fixed)

## A symptom as the reader meets it

The page does <what the reader sees>, and the log holds:

```text
local.ERROR: <the exact message>
```

**Cause:** <why it happens.>

**Fix:** <what to change.>

## An import fails because the file is not served from a public address

The import's status is `failed`, with a message such as:

```text
The file of the Bynder asset <id> is served from <host>, which is not a public address, so it was not downloaded. Nothing was saved.
```

**Cause:** Bynder answered with a download location, or the location redirected, to a host that resolves to a loopback, private, link-local or otherwise reserved address. An import downloads only from public addresses, so a portal's answer cannot make the server fetch from its own network. A message ending `which could not be resolved` means the host name did not resolve to an IPv4 address, and one naming `a location that is not an HTTP or HTTPS address with a plain host name` means the location used another scheme, or a host name with characters outside ASCII.

**Fix:** check that the server resolves the named host the way the public internet does. A DNS server or `hosts` entry that points a Bynder or storage host at an internal address, such as a caching proxy, triggers this refusal; resolve the host to its public address instead.

## Fixed

Problems fixed in a release stay here, with the release that fixed them, instead of being deleted.
