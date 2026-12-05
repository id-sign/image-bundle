# Security policy

## Reporting a vulnerability

Report vulnerabilities privately through GitHub: **Security → Report a vulnerability** in this repository
(<https://github.com/id-sign/image-bundle/security/advisories/new>). Please do not open a public issue or pull request
for a vulnerability before a fix is released.

Include the bundle version, the relevant configuration (`serve_mode`, `cache.path`, `sources`, watermarks) and the
steps or the request that reproduce the problem. The report and its fix are discussed in the private advisory; the
advisory is published, with credit unless you prefer otherwise, once a fixed release is out.

## Supported versions

The bundle is in its 0.x series: security fixes go into the latest release only. Upgrade notes are in
[UPGRADE.md](UPGRADE.md).

## Scope

In scope — the bundle's own code and its documented behaviour, for example:

- generating a variant without a valid signature, or varying signed parameters (width, quality, fit, watermark);
- reading files outside a configured source, or writing or deleting outside the cache directory;
- a response of the bundle that lets an access-controlled image reach someone the firewall would refuse, in
  `serve_mode: controller` with the cache outside the document root;
- script execution through an SVG served by the bundle;
- resource use beyond the configured limits (`max_width`, `max_source_bytes`, `max_source_pixels`).

Out of scope — setups the README describes as public or warns against, such as files under a configured source in
public mode, a cache directory under the document root in controller mode, or a CDN rule that caches regardless of
`Cache-Control`. See [Security model](README.md#security-model) in the README.
