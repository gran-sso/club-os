# Skysys Central License Dashboard & Club OS Commercial Licensing Specification
**Document Version:** 1.0.0  
**Authority:** Skysys Technologies Private Limited (https://www.skysysonline.com)  
**Target Systems:** Skysys Central License Hub (`skysys-licensing-hub`) & Club OS Deployments (`club-os`)  
**Status:** Approved Architectural Standard (Decision D104)

---

## 1. Executive Summary & Purpose

This specification defines the complete commercial licensing architecture for **Club OS** and the standalone **Skysys Central License Web Dashboard**.

Club OS is deployed on-premise or on dedicated VPS instances across various private recreation, social, and sports clubs (e.g., Malabar Club, Cochin Yacht Club, Calicut Cosmopolitan Club). Because clubs vary widely in budget and operational scope, Club OS is modularised into 10 autonomous functional modules.

### Core Architectural Principles
1. **Air-Gapped / Offline Verification:** Club OS never requires real-time internet connectivity to validate licenses. Point-of-Sale (POS) terminals, kitchen order slips, and turnstiles must operate with 100% reliability during internet outages.
2. **Asymmetric Issuer Trust:** Only **Skysys Technologies** holds the authority and cryptographic keys to generate license strings. Clubs only hold verification routines.
3. **Hardware / System Fingerprint Binding:** Each license key is cryptographically bound to a unique club `System ID`. A key issued for Club A cannot be activated by Club B.
4. **Single-Ledger Schema Safety:** Disabling an unlicensed module silences corresponding navigation, routes, and UI without dropping database tables or damaging transactional ledger integrity.
5. **Instant Zero-Downtime Module Upgrades:** When a club purchases an add-on (e.g., Bar POS), Skysys issues an upgraded license string. The club pastes the key into `/admin/product-licensing`, and the module unlocks instantly with zero server restarts or migrations.

---

## 2. The 10 Commercial Modules Catalog

Club OS recognizes exactly 10 commercial modules. Every license payload explicitly lists the authorized module IDs:

| Module ID | Module Human Name | Category | Tier | Core / Add-on | Primary Protected Routes & Resources |
|---|---|---|---|---|---|
| **`membership`** | **Core Membership & Secretariat** | Membership & Governance | Core System | **Core (Always Active)** | Members (`/admin/members`), Member Categories, KYC Vault, Smartcard Issuance. *Cannot be locked.* |
| **`member_portal`** | **Member Self-Service PWA** | Member Experience | Digital Member Suite | Add-on | Member PWA (`/member/*`), Digital ID Card, Self-Service Online Wallet Recharges, Official Notices. |
| **`pos_counter`** | **Bar & Counter POS Terminal** | Hospitality & Commercial | F&B Commercial | Add-on | Touch POS (`/pos`), Table Checks, Running Bar Tabs, Tills, Shift Reconciliation (`/admin/shifts`, `/admin/bills`, `/admin/counters`, `/admin/waiters`). |
| **`inventory`** | **Procurement & Inventory Control** | Operations & Supplies | Supply Chain | Add-on | Wholesale Stocks (`/admin/inventory-items`), Goods Inward Receipts (`/admin/purchase-receipts`), Suppliers (`/admin/suppliers`), Moving Average COGS. |
| **`food_contractor`** | **Food Contractor Settlements** | Hospitality & Commercial | F&B Commercial | Add-on | Kitchen Contractors (`/admin/contractors`), Daily Settlement Batches (`/admin/contractor-settlement-batches`), Payout Vouchers. |
| **`lodging`** | **Guest Rooms & Accommodation** | Hospitality & Lodging | Club Lodging | Add-on | Visual Room Rack (`/admin/room-rack`), Room Reservations (`/admin/room-reservations`), Check-In/Out, Room Folio Billing. |
| **`sports`** | **Sports & Facility Bookings** | Sports & Recreation | Sports & Wellness | Add-on | Badminton Court Matrix (`/admin/court-schedule`), Court Bookings (`/admin/court-bookings`), Gym & Sports Subscriptions (`/admin/facility-subscriptions`). |
| **`hardware_access`** | **Biometric & Turnstile Access** | Security & Hardware | Access Security | Add-on | Gate Controllers, Turnstiles, Biometric RFID Readers, Live Telemetry (`/admin/integration-status`). |
| **`tally_bridge`** | **Tally Prime XML Outbox Bridge** | Accounting & Integrations | Enterprise Accounting | Add-on | Tally XML Connector, Outbox Vouchers, Push/Pull Bridge Tokens (`/admin/integration-status`). |
| **`accounting`** | **Financial Ledger & Departmental P&L** | Accounting & Finance | Enterprise Accounting | Add-on | Double-entry Journals (`/admin/journal-headers`), Chart of Accounts (`/admin/accounts`), Fiscal Periods (`/admin/financial-periods`), Expenses, Reporting Hub (`/admin/financial-reports`). |

---

## 3. Cryptographic License Key Format & Protocol

### 3.1 License String Representation
A Skysys Club OS license key is an offline-verifiable, signed string formatted as:

```
SKYSYS-LIC-{BASE64_URL_SAFE_PAYLOAD}.{HEX_DIGITAL_SIGNATURE}
```

- **Prefix:** `SKYSYS-LIC-`
- **Part 1 (Payload):** Base64-encoded UTF-8 JSON payload (unescaped slashes).
- **Separator:** Period (`.`)
- **Part 2 (Signature):** Hex-encoded digital signature computed over the exact raw JSON payload string.

---

### 3.2 Canonical JSON Payload Schema
The payload inside Part 1 must adhere to this exact schema:

```json
{
  "club_name": "Malabar Club",
  "club_code": "MC",
  "licensee": "Malabar Club Secretariat",
  "system_id": "37FA1B9EC09C1B22",
  "edition": "Enterprise Clubhouse Suite",
  "license_type": "perpetual",
  "issued_at": "2026-11-29",
  "expires_at": null,
  "amc_valid_until": "2027-11-29",
  "modules": [
    "membership",
    "member_portal",
    "pos_counter",
    "inventory",
    "food_contractor",
    "lodging",
    "sports",
    "hardware_access",
    "tally_bridge",
    "accounting"
  ],
  "limits": {
    "max_members": 5000,
    "max_pos_terminals": 10,
    "max_concurrent_tabs": 150
  },
  "metadata": {
    "contract_no": "SKYSYS-2026-MC-001",
    "amc_tier": "Gold Support",
    "support_contact": "+91 98460 00000"
  }
}
```

#### Field Specifications:
- `club_name` *(string, required)*: Official name of the club.
- `club_code` *(string, required)*: Short 2-5 letter identifier (e.g. `MC`, `CYC`, `CCC`).
- `licensee` *(string, required)*: Legal purchasing entity (e.g. "Malabar Club, Vadakkencherry").
- `system_id` *(string, required)*: Unique 16-hex installation fingerprint from the club server.
- `edition` *(string, required)*: Commercial package name (*e.g., "Bar & F&B Edition", "Sports Club Suite", "Enterprise Clubhouse Suite"*).
- `license_type` *(string, default: "perpetual")*: `"perpetual"` (lifetime software ownership) or `"subscription"`.
- `issued_at` *(string YYYY-MM-DD, required)*: Date of license generation.
- `expires_at` *(string YYYY-MM-DD or null, required)*: Software execution expiration date. For perpetual licenses, this is `null` (lifetime operational rights).
- `amc_valid_until` *(string YYYY-MM-DD, required)*: Annual Maintenance Contract (AMC) renewal boundary.
  - **Critical Rule:** If AMC expires, purchased modules **remain 100% active and operational** under the club's perpetual grant. Only new software updates, premium cloud sync (e.g. WhatsApp notifications), and Skysys technical support tickets are held pending AMC renewal.
- `modules` *(array of strings, required)*: List of unlocked module IDs. Must include `'membership'`.
- `limits` *(object, optional)*: Authorized capacity caps for governance auditing.
- `metadata` *(object, optional)*: Commercial contract number and support tier details.

---

### 3.3 Signature Generation & Verification Algorithm

#### Algorithm 1: HMAC-SHA256 (Default / Active Standard)
- **Signature Calculation:**
  ```php
  $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
  $signature = hash_hmac('sha256', $payloadJson, $masterSigningSecret);
  $b64Payload = base64_encode($payloadJson);
  $licenseKey = "SKYSYS-LIC-{$b64Payload}.{$signature}";
  ```
- **Verification Rule:**
  ```php
  $expectedSignature = hash_hmac('sha256', $decodedPayloadJson, $masterSigningSecret);
  $isValid = hash_equals($expectedSignature, $providedSignature);
  ```

#### Algorithm 2: Asymmetric Ed25519 / RSA-4096 (Enterprise Public/Private Standard)
- **Signing at Skysys Central Dashboard:**
  ```php
  // Only Skysys has the private key
  openssl_sign($payloadJson, $binarySignature, $skysysPrivateKey, OPENSSL_ALGO_SHA256);
  $hexSignature = bin2hex($binarySignature);
  ```
- **Verification inside Club OS:**
  ```php
  // Club OS only has the public key
  $isValid = openssl_verify($payloadJson, hex2bin($hexSignature), $skysysPublicKey, OPENSSL_ALGO_SHA256) === 1;
  ```

---

## 4. Hardware & System ID Binding Protocol

To prevent a club from copying their license key onto unauthorized installations, Club OS generates an immutable **System ID**:

```php
public static function getSystemId(): string
{
    $fingerprint = config('app.key') . '|' . config('club.name');
    return strtoupper(substr(hash('sha256', $fingerprint), 0, 16));
}
```

### Verification Rule in Club OS:
When Club OS validates a license key:
1. It verifies the cryptographic digital signature.
2. It compares `$payload['system_id']` with `LicenseManager::getSystemId()`.
3. If `$payload['system_id'] !== $currentSystemId` (and environment is `production`), verification returns status `system_id_mismatch` and falls back to Core Membership.

---

## 5. Specification for Skysys Central License Web Dashboard
*(To be implemented in standalone repo: `skysys-licensing-hub`)*

The Skysys Central License Dashboard is the internal software-as-a-service web portal operated by Skysys executive staff and support engineers.

### 5.1 Technology Recommendations
- **Backend:** Laravel 12 / 13 (PHP 8.4)
- **Administrative Panel:** Filament 4 / 5
- **Database:** PostgreSQL or MySQL
- **Key Custody:** Secure environment vault (`.env` or AWS Secrets Manager) for `SKYSYS_MASTER_SIGNING_KEY` / `SKYSYS_PRIVATE_KEY`

---

### 5.2 Core Database Schema (Central Hub)

#### 1. `clients` (Clubs Directory)
```sql
CREATE TABLE clients (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,             -- e.g. "Malabar Club"
    short_code VARCHAR(10) UNIQUE NOT NULL, -- e.g. "MC"
    legal_entity_name VARCHAR(255) NULL,    -- "The Malabar Club Cultural Society"
    gstin VARCHAR(15) NULL,
    state VARCHAR(50) DEFAULT 'Kerala',
    city VARCHAR(100) NOT NULL,
    primary_contact_name VARCHAR(150),
    contact_email VARCHAR(150) NOT NULL,
    contact_phone VARCHAR(50) NOT NULL,
    amc_billing_cycle ENUM('monthly', 'quarterly', 'annual') DEFAULT 'annual',
    status ENUM('lead', 'onboarding', 'active', 'suspended', 'churned') DEFAULT 'active',
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);
```

#### 2. `installations` (Physical Server Deployments)
```sql
CREATE TABLE installations (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    client_id BIGINT NOT NULL REFERENCES clients(id) ON DELETE CASCADE,
    environment ENUM('production', 'staging', 'dr') DEFAULT 'production',
    system_id VARCHAR(64) NOT NULL,         -- e.g. "37FA1B9EC09C1B22"
    server_ip VARCHAR(45) NULL,
    server_domain VARCHAR(255) NULL,        -- e.g. "portal.malabarclub.com"
    app_version VARCHAR(20) DEFAULT '1.0.0',
    last_heartbeat_at TIMESTAMP NULL,
    notes TEXT NULL,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);
```

#### 3. `licenses` (Issued Cryptographic Keys)
```sql
CREATE TABLE licenses (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    client_id BIGINT NOT NULL REFERENCES clients(id) ON DELETE CASCADE,
    installation_id BIGINT NOT NULL REFERENCES installations(id) ON DELETE CASCADE,
    license_key TEXT NOT NULL,              -- Full "SKYSYS-LIC-..." string
    edition VARCHAR(100) NOT NULL,          -- "Hospitality & Bar Edition"
    modules JSON NOT NULL,                  -- ["membership", "pos_counter", ...]
    issued_at DATE NOT NULL,
    expires_at DATE NULL,                   -- NULL if perpetual
    limits JSON NULL,                       -- {"max_members": 5000, ...}
    contract_ref VARCHAR(100) NULL,
    signature_hash VARCHAR(128) NOT NULL,
    status ENUM('active', 'expired', 'revoked', 'superseded') DEFAULT 'active',
    revocation_reason VARCHAR(255) NULL,
    issued_by_user_id BIGINT NULL,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);
```

#### 4. `license_audit_logs` (Security Log)
```sql
CREATE TABLE license_audit_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    license_id BIGINT REFERENCES licenses(id),
    user_id BIGINT NOT NULL,
    action VARCHAR(50) NOT NULL,            -- 'generated', 'downloaded', 'emailed', 'revoked'
    ip_address VARCHAR(45),
    user_agent TEXT,
    created_at TIMESTAMP
);
```

---

### 5.3 Central Dashboard User Interface & Workflow

#### Screen 1: Client Overview & Fleet Monitoring
- Live summary: Total Clubs (e.g. 12), Active Licenses (10), Expiring within 30 Days (2).
- Table of clubs with active edition, installed modules badge count, and days remaining.

#### Screen 2: 3-Step "Issue License" Wizard
1. **Step 1: Target Club & Installation:** Select client club from dropdown or click "Register New Club". Enter/Paste the club's **System ID** (`37FA1B9EC09C1B22`).
2. **Step 2: Module Selection & Presets:**
   - Pre-packaged Buttons:
     - `Starter Suite` (Membership only)
     - `F&B & Bar Suite` (Membership, POS Counter, Inventory, Food Contractor)
     - `Sports Club Suite` (Membership, Sports Bookings, Gym Plans)
     - `Enterprise Clubhouse Suite` (All 10 Modules)
   - Individual Checkboxes for custom add-ons.
3. **Step 3: Expiry, Capacity & Signing:**
   - Expiration Date picker (*Preset: +1 Year, +3 Years, Perpetual*).
   - Capacity limits (max members, max POS terminals).
   - Click **"Sign & Generate License Key"**.

#### Screen 3: Key Delivery & Official PDF Certificate
Upon signing, the dashboard surfaces:
1. **One-Click Copy Key String:** Copies the exact `SKYSYS-LIC-...` string to clipboard.
2. **1-Click WhatsApp / Email Dispatch:** Sends instructions directly to the club secretary/manager.
3. **Download Official License Certificate (PDF):** A branded, print-ready document featuring:
   - Skysys Technologies Official Seal & Letterhead.
   - Licensee Details, System ID, Contract Ref.
   - Table of Authorized Modules and validity period.
   - QR Code embedding the signed key for physical archive.

---

## 6. Optional Cloud Telemetry & Auto-Renewal Heartbeat API

For clubs whose server has internet access, the Central Dashboard can host an optional, non-blocking telemetry endpoint:

### Endpoint: `POST https://licenses.skysysonline.com/api/v1/telemetry/heartbeat`
- **Request from Club OS (sent daily via scheduled worker):**
  ```json
  {
    "system_id": "37FA1B9EC09C1B22",
    "club_code": "MC",
    "app_version": "1.0.0",
    "installed_license_hash": "8128fff24c009fb8...",
    "metrics": {
      "total_active_members": 462,
      "total_pos_bills_today": 128
    }
  }
  ```
- **Response from Skysys Central Dashboard:**
  ```json
  {
    "status": "ok",
    "license_status": "active",
    "has_update": false,
    "latest_license_key": null
  }
  ```
  *(If the club has renewed their AMC, `latest_license_key` returns the newly signed key string, and Club OS auto-installs it in the background with zero staff intervention!)*

---

## 7. Commercial Module Pricing Packages (Recommended Matrix)

| Package Name | Included Modules | Ideal Target Club |
|---|---|---|
| **Club OS Starter** | • Core Membership & Secretariat | Small rural clubs with minimal budgets starting computerization. |
| **Club OS F&B Edition** | • Core Membership<br>• Bar & Counter POS<br>• Inventory Control<br>• Food Contractor Settlements | Social clubs and officers' messes where bar and dining leakage is the #1 pain point. |
| **Club OS Recreation Edition** | • Core Membership<br>• Sports & Badminton Schedule<br>• Facility Subscriptions | Sports academies, gymnasiums, and tennis/badminton clubs. |
| **Club OS Complete Clubhouse** | • **All 10 Modules Unlocked** | Full-scale clubs with lodging rooms, dining, bar, sports, and formal accounting. |

---

## 8. Summary for Starting the New Project

When creating the new **`skysys-licensing-hub`** project:
1. Initialize a clean Laravel repository outside `malabar-club`.
2. Reference this document (`docs/SKYSYS_LICENSING_SPEC.md`).
3. Set `SKYSYS_MASTER_SIGNING_KEY` in `.env`.
4. Implement the Client model, Installation model, License model, and Filament generator page matching this specification.
5. All keys generated by the new dashboard will be 100% compatible with Club OS out of the box!
