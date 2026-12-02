# OpenID Connect / OAuth client

The OpenID Connect module provides a pluggable client implementation for the
OpenID Connect protocol. The server implementation of the protocol is provided
by OAuth2 Server.

OpenID Connect 1.0 is a simple identity layer on top of the OAuth 2.0 protocol.
It allows Clients to verify the identity of the End-User based on the
authentication performed by an Authorization Server, as well as to obtain basic
profile information about the End-User in an interoperable and REST-like manner.

For a full description of the module, visit the
[project page](https://www.drupal.org/project/openid_connect).

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/openid_connect).


## Contents of this file

- Usage
- Requirements
- Features
- Installation
- Configuration
- ID token verification
- Troubleshooting


## Usage

The module allows you to use an external OpenID Connect login provider to
authenticate and log in users on your site. If a user signs in with a login
provider for the first time on the website, a new Drupal user will be created.
Google for instance uses OpenID Connect to authenticate users across all of
their services.


## Requirements

This module requires no modules outside of Drupal core.

The [firebase/php-jwt](https://github.com/firebase/php-jwt) library and the
PHP OpenSSL extension are required to verify id_token signatures. Both are
installed automatically when the module is installed with Composer. On sites
installed from a tarball without the library, tokens cannot be verified:
logins are denied for clients with the "strict" verification policy and
proceed unverified otherwise, and the problem is reported on the status
report.


## Features

- Supported login providers
- Login with Google
- Client configuration
- Fetching user profile information
- Sign in block

For a more detailed description and instructions please refer to the
documentation [client configuration](https://www.drupal.org/node/2274339).

**Permissions:**

The module adds a new permission section entitled OpenID Connect API with
three new user rights:

- Administer OpenID Connect clients
- Manage own connected accounts
- Set a password for local authentication.


## Installation

Install as you would normally install a contributed Drupal module.
Visit [project page](https://www.drupal.org/project/openid_connect) and
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules)
for further information.


## Configuration

Configuration options are available at

`Administration >> Configuration >> Services >> OpenID Connect`

You can enable clients for login providers and configure their client ID and
client secret which are necessary credentials for authenticating with an OAuth2
server.


## ID token verification

The signature and the standard claims (iss, aud, exp, iat, nbf, nonce) of
the id_token returned by the provider can be verified before any of its
claims, notably the "sub" that maps the Drupal account, are trusted.

Each authorization request carries a random nonce. The id_token must return
the same value in its "nonce" claim. If the provider does not return the
nonce, logins are denied under the "strict" policy. Under the "warn" policy,
each login logs a warning.

Each client offers an "ID token validation" section with the following
settings:

- Verification policy:
  - Strict: deny the login if the id_token cannot be verified (recommended).
  - Warn: log a warning but allow the login. Useful for a staged rollout.
  - Disabled: do not verify (insecure).
- Issuer: the exact "iss" value the id_token must declare.
- JWKS URI: the https URL where the provider publishes its signing keys.
- Allowed signing algorithms: RS256 by default. "none" and HMAC algorithms
  are never accepted.

Newly created clients default to the "strict" policy. Existing clients are
migrated to "warn" when updating the module, so that enabling verification
never locks anyone out; switching them to "strict" is a deliberate
administrator decision, once the issuer and JWKS URI are known and the logs
stay clean.

The Google and Okta clients use the issuer and JWKS URI their provider
publishes when those fields are empty, so they can be switched to "strict"
without entering them:

- Google: issuer https://accounts.google.com, JWKS URI
  https://www.googleapis.com/oauth2/v3/certs.
- Okta: issuer https://{okta_domain}, JWKS URI
  https://{okta_domain}/oauth2/v1/keys.

An entered value takes precedence.

For the generic client, enabling "Auto discover endpoints" fills the empty
issuer and JWKS URI automatically from the provider metadata. For an existing
generic client with auto discovery, saving the client form again is enough
to configure verification.

If your site configuration is managed in version control, remember to export
configuration after updating the module. A client whose imported
configuration does not carry the verification settings behaves as "warn" and
is listed on the status report.

Plain OAuth 2.0 providers that never return a signed id_token (Facebook,
GitHub, LinkedIn) are not affected by these settings.


## Troubleshooting

A standard Drupal block is available to sign in with the login providers for
which clients are enabled.
A single button is shown for each login provider.
In case if the login block does not display on the user's login page, check it
in the blocks list `Administration >> Structure >> Block layout`
