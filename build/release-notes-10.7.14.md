Proclaim 10.7.14 is a security release. It updates the copy of the Guzzle HTTP
library that the YouTube integration bundles, which fixes five advisories. It
makes no changes to the database structure, and there is nothing to do after
updating.

## Security update for the YouTube integration

The YouTube server add-on bundles its own copy of the Guzzle HTTP library. That
copy is updated from 7.15.2 to 7.18.0, which fixes these advisories:

- [GHSA-q8h8-pjjq-cq2h](https://github.com/guzzle/guzzle/security/advisories/GHSA-q8h8-pjjq-cq2h)
  (medium): a malformed proxy URL could silently bypass the configured proxy.
- [GHSA-hpvq-6rrx-pc47](https://github.com/guzzle/guzzle/security/advisories/GHSA-hpvq-6rrx-pc47)
  (medium): a malformed bracketed host could get past host-based checks.
- [GHSA-q8xj-qg45-4pvq](https://github.com/guzzle/guzzle/security/advisories/GHSA-q8xj-qg45-4pvq)
  (low): response header lines could be misread as separate headers.
- [GHSA-fhrc-5gm6-wm85](https://github.com/guzzle/guzzle/security/advisories/GHSA-fhrc-5gm6-wm85)
  (low): the stream handler could disclose proxy credentials to the site at the
  other end of a tunnel.
- [GHSA-gqx6-m769-3x35](https://github.com/guzzle/guzzle/security/advisories/GHSA-gqx6-m769-3x35)
  (low): the stream handler could disclose a URL's fragment in its requests.

Two of the libraries Guzzle relies on are updated with it: guzzlehttp/psr7 to
2.13.7, which also fixes
[GHSA-jwvc-hj95-82hh](https://github.com/guzzle/psr7/security/advisories/GHSA-jwvc-hj95-82hh)
(medium, host confusion from incomplete bracketed host validation), and
guzzlehttp/promises to 2.6.2.

The add-on only sends requests to Google's servers, and Proclaim sets no proxy
for them, so the practical risk was low. The affected versions are no longer
shipped.
