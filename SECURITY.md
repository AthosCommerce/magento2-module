# Security Policy

The AthosCommerce module for Magento 2 (`athoscommerce/magento2-module`) runs inside merchants' stores. It
exports catalog data and handles storefront tracking data. We take security reports about it seriously and
thank everyone who reports issues responsibly.

## Supported versions

Security fixes are released for the latest minor release line. Please upgrade to the latest patch release
before reporting, and check whether the issue still occurs there.

| Version | Supported          |
|---------|--------------------|
| 1.1.x   | :white_check_mark: |
| < 1.1   | :x:                |

## Reporting a vulnerability

**Please do not report security vulnerabilities through public GitHub issues, pull requests or discussions.**

Email **security@athoscommerce.com** with:

- the module version, and the Magento edition and version (Open Source or Adobe Commerce) and PHP version;
- a description of the issue and its impact;
- steps to reproduce, or a proof of concept;
- any known workaround.

Only include the minimum customer or store data needed to show the issue. Do not send real
personal data, credentials or API keys.

## Testing guidelines

- Test only on a Magento installation that you own or run yourself. Do not test on merchants' live stores; we
  cannot authorize testing on them.
- Use test data only. If you come across real customer or store data, stop, do not keep or share it, and tell us
  in your report.
- Do not run denial-of-service, load or spam tests against any AthosCommerce or merchant system.

## What to expect

- We review reports and assess their severity.
- We are happy to work with researchers to understand and fix problems, and may contact you for more details.
- Fixes are released in a new module version and noted in the release notes.

We expect at least 90 days from the date of your report before you disclose the issue publicly. Please
coordinate the disclosure date with us.

## Scope

In scope: the code in this repository (`athoscommerce/magento2-module`).

Out of scope, please report these to their owners instead:

- Magento Open Source or Adobe Commerce core: [Adobe's security reporting](https://helpx.adobe.com/security/alertus.html)
- third-party modules or themes installed in the same store;
- the configuration or hosting of an individual store.

For general support questions that are not security related, contact support@athoscommerce.com.
