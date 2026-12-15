# A4 OAuth scope decision

**Decision** — Defer delegated access. The A4 API accepts no OAuth clients, redirect URIs, third-party issuers or OAuth scopes. No OAuth access, ID or refresh tokens are issued. No OAuth lifetime is configured. The adjacent Gmail mail transport is independent of application sign-in.

| Consumer | Current authorization | Lifetime and permissions |
| --- | --- | --- |
| Main web client | First-party JWT | `JWT_TTL` in minutes, also bounded by session version, idle timeout and account state. Current application roles and ownership checks apply on each request. |
| Guest web client | Public application workflow | No staff token or delegated scope. Existing challenge and application-session checks apply. |
| Native HR download | One artifact | Handoff at most 60 seconds, signed link and cookie at most 10 minutes, both capped by JWT expiry. No general API access. |
| Matching and export workers | Internal services | No user OAuth tokens or delegated access. No external integrations are registered. |

Syriatel AD and its identity provider remain outside the TMS trust boundary. TMS accepts no AD credentials or IdP assertions. Local accounts, role assignments and revocation stay authoritative. Neither email matching nor an AD group alone grants a TMS role.

Before enabling federation, require written approval from Syriatel identity and security owners for the exact issuer, audience, client IDs, redirect URIs, subject mapping, deprovisioning and revocation. A candidate for the main portal only is OIDC Authorization Code with PKCE, `openid` only, a five-minute access token, and no refresh token or offline access. This is a proposal for review. It conveys no application, attachment, export or administrative rights. Any future API delegation requires a separate per-client scope and resource review.
