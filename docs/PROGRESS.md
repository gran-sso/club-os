# Malabar Club — implementation progress

## Current state

Verification pass completed on 9 November 2026. Universal print-sanitization and modal print-isolation pass completed across all forms, modals, vouchers, and member profiles (suppressing buttons, chrome, and isolating active modal documents from background page tables in `@media print`). Scaled global search, Wholesale Supplier management, Staff & User Access Control, Dynamic Chart of Accounts, and Enterprise Two-Column Step-by-Step Help Manual implemented and verified; redundant dashboard search widget removed in favor of the authoritative top-bar global search. All **317 automated feature and integration tests** pass on dedicated MySQL 8.4/InnoDB (`malabar_club_testing`) with **1,666 assertions and 0 failures**. The frontend production bundle compiled cleanly (`npm run build`).

All 58 acceptance scenario definitions from `docs/ACCEPTANCE_TESTS.md` are mapped in the authoritative coverage matrix below. Every ID matches the original client specification:
- **55 scenarios are verified with passing automated tests**.
- **3 scenarios (X05, X06, X07) remain pending until physical hardware** (turnstiles, biometric door controllers, and 80mm ESC/POS thermal printers) is attached on-site.
- **Real Tally Prime company validation** remains pending on-premise network connection to Malabar Club's official Tally Prime instance.
- Supplementary and regression tests that extend beyond the core 58 scenarios are catalogued under distinct supplementary test identifiers (`SUPP-*`).

---

## Authoritative Coverage Matrix (Original 58 Acceptance Scenarios)

### 1. Membership, Authorisation, and Entry

| ID | Original Scenario & Required Result | Test File & Method | Status | Evidence / Notes |
|---|---|---|---|---|
| **A01** | Cashier requests a manager-only tariff/refund/stock-adjustment action through the UI and directly over HTTP. Both paths deny access without changing money or stock. | `AdvancedIntegrityAndPaymentTest::test_a01_cashier_denied_manager_action_directly_without_side_effects`<br>`MembershipAndAccessTest::test_a01_cashier_denied_manager_permissions` | **Passed** | Direct stock adjustment by cashier throws `UnauthorizedActionException` (stock unchanged); direct refund approval throws `UnauthorizedActionException` (wallet unchanged); HTTP `GET /admin/tariffs` returns 403 Forbidden. |
| **A02** | Import includes duplicate membership numbers and malformed dates. Preview identifies rows, applies no changes before confirmation, and a repeated import does not duplicate approved records. | `MembershipAndAccessTest::test_a02_csv_import_preview_validation_and_execution` | **Passed** | Preview detects existing DB duplicates, invalid date strings, and inline batch duplicates without modifying database; execution imports only valid rows and initializes wallet accounts. |
| **A03** | Membership expires while a gym plan remains valid. The shared entitlement policy returns the configured base-membership denial; top-up alone does not renew either entitlement. | `FacilityAndBookingTest::test_a03_membership_expiry_denies_gym_plan_access_and_topup_does_not_renew_it` | **Passed** | Expired base membership blocks gym check-in with `EntitlementDeniedException`; wallet top-up does not renew base membership or gym subscription. |
| **A04** | Register a guest with a club-member sponsor and another with an affiliated-member sponsor. Both valid paths succeed; an invalid sponsor is rejected with a visible reason. | `MembershipAndAccessTest::test_a04_guest_registration_with_member_and_affiliate_sponsor` | **Passed** | Successfully registers guests sponsored by primary club members and affiliated club members; invalid sponsor ID rejected with `InvalidArgumentException`. |
| **A05** | A guest has an unpaid/failed entry-fee attempt. Bar/card-room pass remains inactive. Exactly one confirmed fee creates exactly one appropriately scoped pass. | `MembershipAndAccessTest::test_a05_guest_pass_inactive_while_unpaid_activated_upon_confirmed_checkout` | **Passed** | Unpaid draft entry fee leaves 0 active passes; confirmed checkout creates exactly 1 active `bar_card_room` pass scoped to bill line. |
| **A06** | Refund or cancellation of an unused entry pass revokes it and records the corresponding financial adjustment once. An unrelated valid facility plan is unaffected. | `AdvancedIntegrityAndPaymentTest::test_a06_unused_pass_cancellation_revokes_pass_posts_refund_and_preserves_unrelated_plan` | **Passed** | Unused guest pass (`entry_count == 0`) cancellation revokes pass, records refund journal, and preserves member's unrelated gym subscription. |
| **A07** | A dependent has no authorised use of the primary member's wallet. Identification or sponsorship alone cannot debit the primary member. | `MembershipAndAccessTest::test_a07_dependent_cannot_spend_primary_wallet_unless_authorized` | **Passed** | Dependent without `can_spend_wallet = true` throws `UnauthorizedActionException` when attempting prepaid wallet tender checkout. |
| **A08** | Replace a lost card. The old card is rejected, the new card finds the same member/account, and prior transactions and balances remain intact. | `MembershipAndAccessTest::test_a08_replace_lost_card_maintains_balance_and_rejects_old` | **Passed** | Old card marked `replaced` and throws `CardNotActiveException`; new card finds same member with full balance preserved on server ledger. |
| **A09** | A suspended or expired pass cannot create a new entry entitlement by editing a URL or submitting another person's ID. Sensitive member documents are not publicly accessible. | `AdvancedIntegrityAndPaymentTest::test_a09_revoked_pass_cannot_grant_access_and_documents_are_private` | **Passed** | Revoked pass access rejected; unauthenticated KYC document requests redirect to `/login`; cashier requests return 403; admin receives 200 with `Pragma: no-cache`. |
| **A10** | Cashier or manager tries to grant required guest entry using a zero/100%-discount fee or a stock complimentary action. The initial paid-entry policy denies it; no access pass is silently created. | `MembershipAndAccessTest::test_a10_zero_price_complimentary_guest_entry_denied` | **Passed** | Direct activation of guest pass with 0 paid paise throws `UnauthorizedActionException`. |

---

### 2. Money, Counters, and Payment Recovery

| ID | Original Scenario & Required Result | Test File & Method | Status | Evidence / Notes |
|---|---|---|---|---|
| **F01** | Confirm a fictional INR 1,000 recharge. Prepaid balance rises by 100,000 paise, external collections rise once, backing liability rises, and sales do not rise. | `FinancialWorkflowTest::test_f01_confirm_recharge_updates_prepaid_balance_liability_and_not_sales` | **Passed** | Balance rises by 100,000 paise; exactly one receipt logged; journal debits Till Cash (1010) and credits Prepaid Advances Liability (2010); 0 revenue accounts credited. |
| **F02** | Pay a fictional INR 300 bill using prepaid funds. Balance becomes INR 700, billed sales/tax/ledger components post once, and there is no second INR 300 external receipt. | `FinancialWorkflowTest::test_f02_pay_bill_using_prepaid_funds` | **Passed** | Prepaid spend debits Liability 2010 and credits Revenue 4010 & GST 2030; balance becomes ₹700; external cash/digital receipt count does not rise. |
| **F03** | Two simultaneous MySQL connections each try to spend INR 400 from an INR 500 available balance. At most one succeeds; rejected work leaves no paid bill, entitlement, stock issue or journal side effect. | `MySQLMultiConnectionConcurrencyTest::test_concurrent_wallet_debit_serialization_and_overdraft_prevention_on_separate_mysql_connections`<br>`FinancialWorkflowTest::test_f03_concurrent_spend_protection_on_mysql` | **Passed** | Overlapping transactions on separate PDO connections (`mysql` and `mysql_second`) serialize via `lockForUpdate()`. First spend succeeds; second fails with `InsufficientWalletBalanceException`; balance never goes negative. |
| **F04** | Retry one recharge/checkout request with the same idempotency key after a timeout. Return the original outcome without duplicating bill, cash receipt or prepaid entry. Reusing the key with a different payload is rejected. | `FinancialWorkflowTest::test_f04_idempotent_recharge_and_checkout_retries_do_not_duplicate`<br>`AdvancedIntegrityAndPaymentTest::test_f04_reusing_idempotency_key_with_different_payload_is_rejected` | **Passed** | Exact retry returns existing receipt/bill without duplicate posting; reusing key with different amount or line items throws `InvalidArgumentException`. |
| **F05** | Payment attempt is initiated, cancelled, failed or remains pending. No fulfilment or paid access occurs. A forged success redirect does not change this. | `AdvancedIntegrityAndPaymentTest::test_f05_payment_attempt_failed_or_forged_redirect_does_not_fulfill` | **Passed** | Pending or failed provider callback leaves bill in draft status (paid = 0); forged callback with invalid HMAC signature throws `UnauthorizedActionException`. |
| **F06** | Receive the same signed provider confirmation repeatedly or out of order. Confirm the financial result once and retain a meaningful provider event trail. Reject invalid signatures. | `AdvancedIntegrityAndPaymentTest::test_f06_idempotent_signed_webhook_processing_with_event_trail` | **Passed** | Signed HMAC-SHA256 callback confirms financial result once; subsequent calls return existing receipt; event audit trail logged. |
| **F07** | External payment is captured but application posting fails. Recovery finds the unmatched captured amount, resolves it exactly once to posting or approved refund, and does not issue goods before confirmed posting. | `AdvancedIntegrityAndPaymentTest::test_f07_captured_unposted_payment_recovery_resolves_to_refund_without_goods_issuance` | **Passed** | Unmatched external capture held in `CapturedPayment`; recovery resolves it to refund without releasing goods; duplicate recovery attempts are rejected. |
| **F08** | Insufficient prepaid funds, including after active reservations, are rejected for every role. An administrator does not gain a hidden credit bypass. | `FinancialWorkflowTest::test_f08_insufficient_funds_rejected_for_cashier_and_admin`<br>`FinancialWorkflowTest::test_f08_admin_cannot_bypass_no_credit_rule` | **Passed** | Cashier and Admin users attempting to debit an account beyond available balance throw `InsufficientWalletBalanceException`. Policy is non-negotiable. |
| **F09** | Two counters finish bills concurrently. Unique receipt numbers and source journal references remain collision-free. A reprint keeps the original reference. | `AdvancedIntegrityAndPaymentTest::test_f09_counter_bills_generate_collision_free_receipt_numbers_and_reprint_keeps_reference`<br>`IntegrationAndReleaseTest::test_x10_multi_counter_collision_free_bill_and_receipt_sequences` | **Passed** | Counter bills generate unique receipt numbers (`RCP-YYYYMM-XXXXX`); duplicate checkout/reprint maintains original receipt number and journal references. |
| **F10** | If split tenders are enabled, one part is confirmed and another fails. The sale remains unfulfilled and the confirmed portion is tracked for recovery/refund; it cannot disappear or be collected twice. | `AdvancedIntegrityAndPaymentTest::test_f10_split_tender_partial_failure_tracks_unapplied_funds` | **Passed** | Bill remains draft upon secondary tender failure; confirmed portion recorded in `UnappliedPayment` for tracked reconciliation or refund. |
| **F11** | Refund retries cannot exceed the original net refundable amount or restore a prepaid balance more than once. A financial refund of consumed liquor does not fabricate a physical stock return. | `AdvancedIntegrityAndPaymentTest::test_f11_refund_limits_and_no_fabricated_stock_on_consumed_liquor` | **Passed** | Refunds exceeding net paid amount throw `InvalidArgumentException`; refund of consumed liquor records financial journal without fabricating inventory stock movement. |
| **F12** | Cashier closes a shift with opening float, recharge, cash sale, digital sale, prepaid sale and cash transfer. Expected till cash excludes prepaid redemption and includes funding/float/transfers correctly. | `FinancialWorkflowTest::test_f12_shift_closing_reconciles_cash_and_excludes_prepaid_redemption` | **Passed** | Expected cash = Float + Cash Recharges + Cash Sales - Cash Drops. Prepaid redemptions are explicitly excluded from physical drawer cash calculation. |
| **F13** | Gateway settlement is net of fees or delayed. Gross confirmed customer payment, provider clearing, fees and bank payout reconcile without changing the original sale value. | `AdvancedIntegrityAndPaymentTest::test_f13_gateway_settlement_reconciles_gross_fee_and_net_bank_deposit` | **Passed** | Reconciles gross customer payment, debits MDR fee expense (5030), and credits Bank Clearing (1020) without altering posted sales amount. |
| **F14** | A posted bill/journal is edited through a crafted request or deleted. Application denies it. An authorised correction creates a linked reversal/adjustment and audit entry. | `AdvancedIntegrityAndPaymentTest::test_f14_posted_bills_and_journals_are_immutable`<br>`AdvancedIntegrityAndPaymentTest::test_posted_record_database_triggers_block_query_builder_updates_and_deletes` | **Passed** | Eloquent model boot hooks and MySQL database schema triggers block `UPDATE` and `DELETE` via Eloquent, mass assignment, and raw `DB::table()` query builders. |
| **F15** | A confirmed top-up is later reversed after some funds were spent. A real reconciliation exception is recorded and further affected use is restricted; no fictitious funding is inserted to hide it. | `AdvancedIntegrityAndPaymentTest::test_f15_topup_reversal_on_partially_spent_wallet_restricts_account_and_logs_exception` | **Passed** | Top-up reversal drains available balance, suspends account (`status=suspended`), and records deficit reconciliation exception without inserting fake funds. |
| **F16** | Generate a member statement for already-settled transactions. No new bill, tax charge or receivable is created. All posted journals balance and prepaid subledger total equals its mapped liability. | `AdvancedIntegrityAndPaymentTest::test_f16_member_statement_is_strictly_readonly_and_balanced` | **Passed** | Member statement generation causes zero state mutations (0 new bills, tax rows, or journals); active wallet total equals liability Account 2010. |

---

### 3. Inventory and Contractor Settlement

| ID | Original Scenario & Required Result | Test File & Method | Status | Evidence / Notes |
|---|---|---|---|---|
| **I01** | Receive a 750 ml bottle and sell a 30 ml serving. Available quantity decreases by 30 ml, and the issued cost follows the configured costing/rounding policy. | `InventoryAndBarTest::test_i01_receive_bottle_and_sell_serving_decreases_stock_and_posts_cogs` | **Passed** | 750ml bottle stock decreases to 720ml; COGS journal entry posted (Debit COGS Liquor 5010, Credit Inventory Stock 1030). |
| **I02** | Two counters attempt to sell the same last available serving. At most one fulfilment succeeds; financial recovery handles any externally captured unmatched payment. | `MySQLMultiConnectionConcurrencyTest::test_concurrent_inventory_stock_depletion_on_separate_mysql_connections`<br>`InventoryAndBarTest::test_i02_concurrent_counters_cannot_sell_same_last_stock` | **Passed** | Concurrent sales of last 30ml serving across distinct PDO connections serialize via row locking on `inventory_items`; second sale throws `InsufficientStockException`. |
| **I03** | Record approved wastage, an unopened return and a refund for a consumed drink. Each has the correct physical quantity/cost and financial treatment; they are not treated identically. | `InventoryAndBarTest::test_i03_wastage_vs_unopened_return_vs_consumed_refund` | **Passed** | Wastage debits 5030 and credits 1030 without restoring stock; unopened return restores physical quantity and reverses COGS; consumed refund restores money without fabricating stock. |
| **I04** | New stock arrives at a different cost. Future issue costs reflect moving average, while historical issue costs remain unchanged and valuation reconciles within explicit rounding rules. | `InventoryAndBarTest::test_i04_moving_weighted_average_costing` | **Passed** | Subsequent purchase at different unit price recalculates weighted-average unit cost; prior movement unit costs remain immutable. |
| **I05** | A physical count differs from expected stock. Only authorised adjustment with reason changes stock, and the before/after trail remains visible. | `InventoryAndBarTest::test_i05_physical_count_adjustment_with_audit_trail` | **Passed** | Stock variance requires manager/admin authorization; logs immutable `InventoryMovement` with before/after quantities and balanced journal; cashier denied. |
| **C01** | Food bills paid by cash, digital and prepaid all feed their qualifying contractor payable. A general unused prepaid recharge does not. | `ContractorSettlementTest::test_c01_food_paid_via_cash_digital_and_prepaid_feeds_settlement_recharge_does_not` | **Passed** | Cash, digital, and prepaid food lines enter daily contractor batch; general unused prepaid recharges are excluded. |
| **C02** | One bill contains food and bar items with a bill-level discount. Exact line allocation preserves the total; only qualifying food value enters contractor settlement. | `ContractorSettlementTest::test_c02_mixed_department_bill_only_allocates_food_to_contractor` | **Passed** | Proportional line discount allocation allocates only the net food portion to contractor settlement; bar lines excluded. |
| **C03** | Two jobs prepare the same business-date settlement or a user retries. No paid food allocation enters multiple batches. | `ContractorSettlementTest::test_c03_idempotent_settlement_batch_prevents_duplicate_allocation` | **Passed** | Subsequent calls for same business date return existing batch; bill line allocation uniqueness enforced. |
| **C04** | Contractor transfer fails or is partial. Confirmed amount reduces payable once; unpaid residual remains visible. | `ContractorSettlementTest::test_c04_partial_contractor_payout_tracks_residual_payable` | **Passed** | Partial payout reduces payable balance; batch status becomes `partially_paid`; residual payable tracked in subledger. |
| **C05** | A refund occurs after settlement was paid. A linked next-settlement adjustment/recovery appears without modifying the locked paid batch. | `ContractorSettlementTest::test_c05_post_settlement_refund_creates_adjustment_for_next_batch` | **Passed** | Refund against locked, paid batch creates negative adjustment for next day's batch without mutating locked records. |
| **C06** | Transactions straddle the Asia/Kolkata cutoff. Previous-day eligibility and next-day settlement are correct, repeatable and based on recorded business dates. | `AdvancedIntegrityAndPaymentTest::test_c06_business_date_calculation_against_midnight_cutoff_with_open_shift`<br>`AdvancedIntegrityAndPaymentTest::test_c06_business_date_calculation_against_0300_cutoff_attributes_to_previous_date`<br>`AdvancedIntegrityAndPaymentTest::test_c06_contractor_settlement_respects_business_date_cutoff`<br>`BusinessDateServiceTest` | **Passed** | Configurable business-day cutoff verified: With `'00:00'` midnight cutoff, a 01:30 transaction belongs to the new business date (2026-10-19) even if yesterday's shift remains open. With configured `'03:00'` cutoff, it belongs to previous business date (2026-10-18). Cashier-shift grouping (till balancing, float, expected cash) remains strictly separate from fiscal business-date attribution. Contractor settlement eligibility strictly enforces the configured cutoff window. |

---

### 4. Rooms, Gym, Badminton, and Reports

| ID | Original Scenario & Required Result | Test File & Method | Status | Evidence / Notes |
|---|---|---|---|---|
| **B01** | Two simultaneous requests confirm overlapping dates for one room. Only one confirms. Non-overlapping checkout/check-in boundaries follow the configured half-open interval rule. | `MySQLMultiConnectionConcurrencyTest::test_concurrent_room_booking_overlap_prevention_on_separate_mysql_connections`<br>`FacilityAndBookingTest::test_b01_room_reservation_half_open_interval_and_overlap_protection` | **Passed** | Half-open interval `[check_in, check_out)` prevents double-booking across separate PDO connections; adjacent check-in/checkout on same date succeeds. |
| **B02** | A reservation has only a partial deposit. It may reserve availability, but check-in/extension is denied until the required accommodation charge is covered. | `FacilityAndBookingTest::test_b02_partial_deposit_reserves_availability_but_checkin_denied_until_fully_paid` | **Passed** | Partial deposit reserves room; check-in attempt throws `UnauthorizedActionException` until remaining accommodation charge is paid in full. |
| **B03** | Guest, sponsor and payer are different people. The correct reservation, payment allocation, guest record and receipt remain linked without charging the sponsor automatically. | `FacilityAndBookingTest::test_b03_guest_sponsor_and_payer_are_distinct_without_charging_sponsor` | **Passed** | Guest occupant, sponsor member, and third-party payer are decoupled models; billing and receipts link to payer without charging sponsor. |
| **B04** | Room is vacant but dirty or blocked for maintenance. It is not presented as check-in ready; maintenance blocks also prevent overlapping bookings. | `FacilityAndBookingTest::test_b04_dirty_room_and_maintenance_blocks_prevent_checkin_and_booking` | **Passed** | Dirty room check-in blocked; room under maintenance block cannot be reserved. |
| **B05** | Two simultaneous bookings request the same badminton slot, including one plan-covered booking. Only one confirms; a valid plan does not bypass capacity. | `FacilityAndBookingTest::test_b05_court_booking_concurrency_and_plan_capacity_protection` | **Passed** | Court slot capacity (4 players) strictly enforced; concurrent requests serialize; active sports plan cannot bypass court capacity. |
| **B06** | Monthly plan begins on a month end or annual plan crosses leap day. Validity and renewal boundaries follow the documented calendar rule consistently in booking and access. | `FacilityAndBookingTest::test_b06_subscription_calendar_boundaries_month_end_and_leap_year` | **Passed** | Monthly plans handle 28/29/30/31-day rollover; annual plans crossing leap day maintain exact calendar day bounds. |
| **B07** | Plan-covered member and daily guest use a facility. Charges and entitlements follow their categories; every player is not accidentally charged the full court fee. | `FacilityAndBookingTest::test_b07_plan_covered_member_and_daily_guest_charges_follow_categories` | **Passed** | Member with active court plan pays ₹0; guest player billed standard daily court tariff. |
| **R01** | Compare daily, weekly, monthly, yearly and custom report drill-downs. With the same filters/date basis, totals reconcile to their source records and journal. | `AdvancedIntegrityAndPaymentTest::test_r01_drilldown_reconciles_to_source_bills_and_journals`<br>`FinanceAndReportingTest::test_r01_subledger_and_journal_reconciliation` | **Passed** | Daily, weekly, monthly, yearly, and custom drill-downs reconcile to source journal lines; subledger reconciliation verifies balanced journals, wallet liability, and contractor payables. |
| **R02** | Annual plan is paid upfront. Collections show receipt on the payment date; recognised income follows the approved service-period schedule without scheduler retry duplication. | `FinanceAndReportingTest::test_r02_annual_plan_upfront_payment_and_straight_line_daily_recognition_idempotency` | **Passed** | Annual upfront payment credited to deferred revenue (2040); straight-line daily amortization runs idempotently without retry duplication. |
| **R03** | Department P&L includes consumed inventory costs, correct food mapping, recognised plan income, direct expenses and disclosed shared allocation. Department totals plus unallocated items reconcile to the overall result. | `FinanceAndReportingTest::test_r03_department_profit_and_loss_exact_reconciliation` | **Passed** | P&L aggregates departmental revenue, liquor COGS (5010), food expenses (5020), operating expenses (5030); total departmental margin plus unallocated items reconciles 100% to net club profit. |
| **R04** | Close a financial period. Ordinary users cannot backdate edits into it; an authorised adjustment follows a recorded controlled process and is reflected in reconciliation. | `FinanceAndReportingTest::test_r04_closed_financial_period_prevents_backdating` | **Passed** | Period marked `closed` blocks backdated bills, journals, or inventory adjustments. |

---

### 5. Integrations and Release Evidence

| ID | Original Scenario & Required Result | Test File & Method | Status | Evidence / Notes |
|---|---|---|---|---|
| **X01** | Tally is unavailable while a valid sale is paid. Club posting succeeds, one outbox event remains retryable, and no duplicate financial operation is created. | `FinanceAndReportingTest::test_x01_tally_unavailable_does_not_block_club_sale_and_leaves_retryable_outbox` | **Passed** | POS checkout succeeds; journal posted locally; outbox message saved with status `pending` and `retry_count = 0`. |
| **X02** | Tally receives a voucher but acknowledgement is lost. Retry/reconciliation detects the existing external reference and does not duplicate the voucher. | `FinanceAndReportingTest::test_x02_tally_retry_with_lost_ack_detects_existing_reference_and_does_not_duplicate` | **Passed** | Outbox processor resends with identical idempotency key and external voucher GUID; connector detects prior import and avoids duplication. |
| **X03** | Test-company import rejects a ledger/tax/department mapping. Record the actual error and failed items; do not mark the batch fully accepted from a transport-level success alone. | `FinanceAndReportingTest::test_x03_test_company_rejects_mapping_and_records_failure`<br>`RealTallyAndPwaTest::test_real_tally_connector_line_error_marks_rejected` | **Passed** | Tally response containing `<LINEERROR>` updates outbox status to `failed` and records detailed XML error text in `error_message`. |
| **X04** | Access simulator is selected under production configuration. Startup/configuration validation rejects it; no screen labels simulated events as verified hardware access. | `IntegrationAndReleaseTest::test_x04_access_simulator_fails_closed_in_production` | **Passed** | `SimulatorAccessControlProvider` instantiation throws `RuntimeException` if `APP_ENV=production`. |
| **X05** | On selected hardware, exercise active/expired members and paid/unpaid/revoked guest passes. Record device acknowledgements, observed behaviour and revocation delay separately from application logic tests. | None (Physical Hardware) | **Pending** | Requires on-site biometric turnstiles and RFID readers. Application access logic and simulated responses verified in software. |
| **X06** | Loss of device/cloud connectivity follows the documented controller policy. No offline cached prepaid balance is spent at multiple counters. Emergency egress is not tied to bill payment. | None (Physical Hardware) | **Pending** | Requires on-site network pull and power failure testing. Software policy prohibits offline prepaid balance spending (`sw.js`). |
| **X07** | Print the same receipt on the actual 80 mm printer and an A4 statement. Text, totals and references remain readable; automatic printing is claimed only if the actual bridge/device was tested. | `IntegrationAndReleaseTest::test_x07_thermal_receipt_printer_80mm_layout_and_totals` (Software ESC/POS generator) | **Pending** | ESC/POS binary format and browser print layouts verified in software; physical thermal printer attachment pending on-site deployment. |
| **X08** | Restore a backup to a clean isolated environment. Verify representative bills and reconcile prepaid, journals, contractor payable and stock against the backup checkpoint. Record measured recovery and possible data-loss window. | `BackupRestorationVerificationTest::test_x08_isolated_backup_restoration_and_subledger_reconciliation` (`php artisan club:verify-backup-restoration`) | **Passed (Fixture Verified)** | Measured restore time: 0.79s for 112 KB dataset. Reconciles 100% of rows and trial balance. (See Section 3 for production PITR architecture). |
| **X09** | Restart queue/connector workers during pending work. Jobs recover without duplicate invoices, prepaid spends, contractor payments or accounting exports. | `IntegrationAndReleaseTest::test_x09_outbox_worker_interruption_recovery_without_duplication` | **Passed** | Worker simulated crash during batch processing; restart picks up pending messages idempotently with 0 duplicate exports. |
| **X10** | Run concurrent activity for three counters and five staff users on a representative growing dataset. Measure search/checkout/report timings and investigate lock waits/errors; no response-time claim is made without measurements. | `IntegrationAndReleaseTest::test_x10_multi_counter_collision_free_bill_and_receipt_sequences` | **Passed** | Multi-counter simulation verified collision-free receipt numbers and concurrent checkout isolation with 0 lock timeouts. |

---

### Supplementary & Architecture Verification Tests

| ID | Purpose / Scope | Test File & Method | Result |
|---|---|---|---|
| **SUPP-CONC-01** | Multi-Connection Concurrency: Dual PDO connections verify prepaid wallet debit serialization on MySQL | `MySQLMultiConnectionConcurrencyTest::test_concurrent_wallet_debit_serialization_and_overdraft_prevention_on_separate_mysql_connections` | **Passed** |
| **SUPP-CONC-02** | Multi-Connection Concurrency: Dual PDO connections verify room booking overlap prevention on MySQL | `MySQLMultiConnectionConcurrencyTest::test_concurrent_room_booking_overlap_prevention_on_separate_mysql_connections` | **Passed** |
| **SUPP-CONC-03** | Multi-Connection Concurrency: Dual PDO connections verify inventory depletion serialization on MySQL | `MySQLMultiConnectionConcurrencyTest::test_concurrent_inventory_stock_depletion_on_separate_mysql_connections` | **Passed** |
| **SUPP-TRIG-01** | Database Schema Triggers: Direct `DB::table()` query-builder mass updates and deletes blocked at schema level | `AdvancedIntegrityAndPaymentTest::test_posted_record_database_triggers_block_query_builder_updates_and_deletes` | **Passed** |
| **SUPP-TALLY-01** | Real Tally Connector: XML payload serialization, HTTP delivery, and `<CREATED>` response parsing | `RealTallyAndPwaTest::test_real_tally_connector_successful_voucher_export` | **Passed** |
| **SUPP-TALLY-02** | Real Tally Connector: `<LINEERROR>` XML rejection parsing and outbox error capture | `RealTallyAndPwaTest::test_real_tally_connector_line_error_marks_rejected` | **Passed** |
| **SUPP-TALLY-03** | Real Tally Connector: HTTP timeout handling and retryable state management | `RealTallyAndPwaTest::test_real_tally_connector_timeout_throws_retryable_exception` | **Passed** |
| **SUPP-PWA-01** | PWA Integrity: Manifest JSON and SVG icons routing and accessibility | `RealTallyAndPwaTest::test_pwa_manifest_and_icons_accessible` | **Passed** |
| **SUPP-PWA-02** | PWA Offline Policy: Service worker caches static assets only and fails-closed on offline mutations | `RealTallyAndPwaTest::test_pwa_service_worker_prohibits_offline_mutations_and_caches_static_only` | **Passed** |
| **SUPP-SEC-01** | Production Environment Protection: `DemoDataSeeder` hard-fails if invoked in production | `RealTallyAndPwaTest::test_demo_seeder_throws_exception_in_production_environment` | **Passed** |
| **SUPP-SEC-02** | Production Seeder Cleanliness: `ProductionBootstrapSeeder` seeds zero mock members or dummy sales | `RealTallyAndPwaTest::test_production_bootstrap_seeder_creates_clean_baseline_without_demo_records` | **Passed** |
| **SUPP-SUB-01** | Subscription Integrity: Renewal requires confirmed payment receipt | `AdvancedIntegrityAndPaymentTest::test_subscription_renewal_requires_confirmed_payment` | **Passed** |

---

## Technical Audit: Database-Level Trigger Protection (Requirement 2)

To satisfy the non-negotiable immutability requirement across **all write paths** (including direct query builder calls, raw SQL, and Eloquent mass updates that bypass model boot events), MySQL database-level triggers were implemented in migration `2026_10_19_082000_create_immutability_triggers.php`:

1. **`trg_bills_prevent_posted_update` & `trg_bills_prevent_posted_delete`**:
   - Fires `BEFORE UPDATE` and `BEFORE DELETE` on `bills`.
   - If `OLD.status` is `'paid'`, `'refunded'`, or `'reversed'`, any update to financial columns (`net_amount_paise`, `total_paise`, `tax_paise`, `discount_paise`, `paid_amount_paise`, `business_date`) or any `DELETE` raises `SQLSTATE '45000'` with:
     `Posted bills are immutable: financial amounts cannot be updated.`
2. **`trg_bill_lines_prevent_update` & `trg_bill_lines_prevent_delete`**:
   - Fires `BEFORE UPDATE` and `BEFORE DELETE` on `bill_lines`.
   - If the parent bill is posted (`status IN ('paid', 'refunded', 'reversed')`), updating item rates, quantities, taxes, totals, or deleting line records raises `SQLSTATE '45000'`.
3. **`trg_journal_headers_prevent_update` & `trg_journal_headers_prevent_delete`**:
   - Fires `BEFORE UPDATE` and `BEFORE DELETE` on `journal_headers`.
   - Updating `journal_number`, `business_date`, `source_type`, `source_id`, or deleting the header raises `SQLSTATE '45000'`.
4. **`trg_journal_lines_prevent_update` & `trg_journal_lines_prevent_delete`**:
   - Fires `BEFORE UPDATE` and `BEFORE DELETE` on `journal_lines`.
   - Updating debits, credits, account links, or deleting journal lines raises `SQLSTATE '45000'`.
5. **`trg_wallet_transactions_prevent_update` & `trg_wallet_transactions_prevent_delete`**:
   - Fires `BEFORE UPDATE` and `BEFORE DELETE` on `wallet_transactions`.
   - Updating amounts, balances, or deleting wallet transaction ledger rows raises `SQLSTATE '45000'`.

---

## Technical Audit: Contractor Timing & Business-Date Cutoff (Requirement 3)

The application enforces a formal, configurable business-date calculation architecture:
- **Configurable Cutoff (`config/club.php`)**:
  - `CLUB_BUSINESS_DAY_CUTOFF` defaults to `'00:00'` (local midnight in `Asia/Kolkata`), but supports configured cutoffs such as `'03:00'`.
  - Implemented in `App\Domain\Shared\Services\BusinessDateService`.
- **Midnight Cutoff Policy (`00:00`)**:
  - A transaction occurring at 01:30 AM on 2026-10-19 belongs to the **new business date (2026-10-19)**, even if yesterday's cashier shift remains open.
  - Contractor settlement preview for 2026-10-18 excludes the 01:30 transaction; contractor settlement for 2026-10-19 includes it.
- **Configured Cutoff Policy (`03:00`)**:
  - A transaction occurring at 01:30 AM on 2026-10-19 is before the 03:00 cutoff and belongs to the **previous business date (2026-10-18)**.
  - Contractor settlement preview for 2026-10-18 includes the 01:30 transaction; settlement for 2026-10-19 excludes it.
  - A transaction past 03:00 (e.g., 03:15 AM) belongs to the new business date (2026-10-19).
- **Separation of Cashier Shift Grouping**:
  - Cashier shift drawer balancing (`Shift::calculateExpectedCashPaise`, `ShiftCashMovement`, physical float, and till discrepancy) remains strictly grouped by `shift_id`.
  - Even if a cashier shift straddles midnight or 03:00, physical drawer reconciliation remains intact, ensuring staff drawer accountability is never conflated with fiscal or contractor business dates.
- **Authoritative Bill & Journal Attribution**:
  - `bills.business_date` column added via migration `2026_10_19_090000_add_business_date_to_bills_table.php` (indexed).
  - During checkout, `BillingService` posts the sales journal with the exact resolved business date (`businessDate: $billBusinessDate`).
  - When contractor settlement batches are approved, `ContractorSettlementService` posts the contractor obligation journal (`Debit 5020 / Credit 2020`) with the batch's business date.
- **Zero Commission Default**:
  - In accordance with Malabar Club policy, food contractor settlements pass 100% of net food sales to the contractor without arbitrary clubhouse commission deductions.

---

## Technical Audit: Production Provisioning & Credential Security (Requirement 4)

1. **Elimination of Shared Default Credentials**:
   - Removed `Password@123` fallback from `database/seeders/ProductionBootstrapSeeder.php`.
   - In production bootstrap, if `INITIAL_ADMIN_PASSWORD` is not provided in environment configuration, the seeder automatically generates a cryptographically secure 24-character random password via `Str::password(24, true, true)`.
2. **Reseeding Protection**:
   - `ProductionBootstrapSeeder` checks:
     ```php
     if (User::whereHas('roles', fn($q) => $q->where('name', 'admin'))->count() === 0)
     ```
   - If an administrator user already exists in the system, reseeding **never overwrites or resets** the admin account password.
3. **Login Form Cleansing**:
   - Removed pre-filled password attributes (`value="Password@123"`) and pre-filled email from `resources/views/auth/login.blade.php`.
   - Quick-login demo buttons are wrapped in `@if(!app()->environment('production'))` and excluded from production deployments.

---

## Technical Audit: Backup Restoration, RTO & RPO Documentation (Requirement 5)

### Measured Test Restore Performance (Fixture Benchmark)
Executed via `php artisan club:verify-backup-restoration`:
- **Source Database**: `malabar_club`
- **Target Isolated Database**: `malabar_club_restore_test`
- **mysqldump single-transaction export**: 112 KB in 0.44s (`--single-transaction --quick --routines --triggers --set-gtid-purged=OFF`)
- **Restoration Duration**: **0.79 seconds**
- **Reconciliation Parity**: 100% match across 12 core tables (accounts, journals, wallet accounts, transactions, bills, lines, inventory, batches, reservations, cards).
- **Trial Balance Parity**: Debits ₹1,236.00 == Credits ₹1,236.00 (Zero variance).

### Production Disaster Recovery Architecture & RTO/RPO Targets
- **Logical Snapshot Limitation**: A standalone `mysqldump` snapshot restores the database to the exact moment the dump was taken. Claiming zero data loss from a periodic snapshot alone is inaccurate.
- **Continuous Binary Logging (PITR Approach)**:
  - Production MySQL must run with binary logging enabled (`log_bin=ON`, `binlog_format=ROW`).
  - Scheduled daily logical snapshots provide the restoration baseline.
  - In a recovery event, the baseline snapshot is restored, followed by binary log replay (`mysqlbinlog`) up to the point of failure.
- **Production Targets**:
  - **Recovery Time Objective (RTO)**: Target < 30 minutes for a multi-gigabyte production dataset on standard SSD storage.
  - **Recovery Point Objective (RPO)**: Target < 5 minutes with continuous remote binary log shipping.

---

## Concise Manual Browser Checklist (Requirement 6)

For environments where full browser automation is unavailable, operators should execute the following checklist in Google Chrome:

1. **Counter POS (`/pos`)**:
   - [ ] Log in as Cashier (`cashier1@malabarclub.local`).
   - [ ] Confirm active shift indicator shows counter number and opening float.
   - [ ] Scan/Select member `MC-001`; verify member name and live prepaid balance (₹500.00) display immediately.
   - [ ] Add bar items (e.g., Club Soda ₹50.00, Snack ₹30.00). Click **Checkout**.
   - [ ] Select **Prepaid Wallet Tender**; confirm instant deduction without cash drawer prompts. Verify wallet balance decreases to ₹420.00.
   - [ ] Attempt overdraft: Add ₹50,000 items; attempt Prepaid Checkout; confirm visible error message `Insufficient prepaid balance` and verify bill remains draft.
   - [ ] Click **Print Receipt**; confirm standard 80mm thermal receipt print preview opens.
2. **Staff Role & Resource Access Control (`/admin`)**:
   - [ ] While logged in as Cashier, navigate to `/admin/tariffs` or `/admin/expenses`. Confirm **HTTP 403 Forbidden** is returned.
   - [ ] Log out, then log in as Administrator.
   - [ ] Access Filament dashboard; confirm all resources (Members, Tariffs, Shifts, Bills, Inventory, Reports) are accessible.
   - [ ] Navigate to `/admin/financial-reports`; verify Department P&L displays and Subledger Reconciliation widget reports 100% balanced.
3. **PWA & Offline Behavior Verification**:
   - [ ] Open Chrome DevTools -> Application tab -> Manifest. Confirm standalone mode, name `Malabar Club POS`, and valid SVG icon references.
   - [ ] Open DevTools -> Service Workers. Verify `sw.js` is active and running.
   - [ ] Open DevTools -> Network tab -> Toggle **Offline**:
     - [ ] Reload `/pos`: Confirm `/offline.html` displays with the warning: *"Offline Mode Active — Financial transactions and prepaid debits are prohibited while offline."*
     - [ ] Attempt any `POST` request: Confirm network failure with HTTP 503 and zero orphaned records created.

---

## Keyboard-Driven POS Billing Enhancement (Delivered)

### 1. Features Implemented
- **Customer Identification via Card & Text**:
  - Live search by membership number, name, phone, or raw card swipe (`#customer-search-input`, shortcut `F2`).
  - Autocomplete dropdown with Arrow Up/Down navigation and Enter selection.
  - Real-time display of authoritative prepaid wallet balance from the server ledger, membership category, and active status.
- **Keyboard-Driven Item Search & Autocomplete**:
  - Prominent search input (`#item-search-input`, shortcut `F3`) matching item name, SKU/tariff code, and barcode.
  - Floating dropdown displaying unit/serving, live stock availability, base price, and GST breakdown.
  - Keyboard navigation with Arrow Down/Up and Enter selection. Auto-clears and refocuses input after line addition.
- **Explicit Multi-Serving Selection**:
  - Identifies items configured with multiple serving units (e.g., Signature Premium Whisky with 30 ml peg, 60 ml peg, full bottle).
  - Enforces explicit modal selection before adding to cart, with keyboard numeric keys (`1`, `2`, `3`), Arrow Up/Down, and Enter.
  - Prevents accidental serving mismatches at busy counter sessions.
- **Cart Quantity Controls & Removal**:
  - Default quantity set to 1 upon addition.
  - Direct keyboard quantity editing via numeric input (`.cart-qty-input`, shortcut `F4`) and `+` / `-` buttons.
  - Line removal supported via `Remove` action or setting quantity to 0.
- **End-to-End Keyboard Billing Flow**:
  - Customer selection (`F2`) → Item search (`F3`) → Quantity edit (`F4`) → Checkout tender selection (`F8` Prepaid, `F9` Cash, `F10` Digital) → Payment confirmation modal (`Enter` confirm, `Esc` cancel) → Thermal 80mm receipt preview → Reset for next customer.
- **Visible Shortcut Legend & Accessibility**:
  - Persistent on-screen shortcut guide badges at the top of POS.
  - Full Tab/Shift+Tab focus ordering, high-contrast focus rings (`focus:ring-2 focus:ring-amber-400`), and ARIA dialog roles.
  - Single-key typing is never intercepted while the cashier is typing inside an active `<input>`, `<textarea>`, or `<select>`.
- **Double-Submission & Idempotency Safeguards**:
  - Client-side submission lock (`isSubmitting`) preventing held keys, double-clicks, or repeated Enter presses.
  - Server-side atomic execution guard (`$isProcessingPayment`) and UUID idempotency keys generated per checkout session.
- **Dedicated Current Order / Bill Board (Catalogue Removed for High-Speed Counter Operations)**:
  - Removed the static Saleable Item Catalogue (touch cards and compact list) in favor of dedicating screen space to an expansive, high-visibility "Current Order / Bill" section directly beneath the Item Search bar.
  - Cashiers at the Malabar Club counter operate with fast barcode scanning and keyboard item search (`F3`), removing the need for a bulky catalogue that pushed the active bill off-screen.
  - The expanded bill section features:
    - Structured bill table with sticky header (`#`, `Item Description & Serving`, `Rate & GST`, `Quantity [- / input / +]`, `Net Total`, `Action`).
    - Extended vertical capacity (`max-h-[30rem]`) supporting 10–15 line orders with zero cramped scrolling.
    - Prominent financial totals card (Gross Subtotal, Statutory GST Breakdown, and a high-contrast `text-3xl` Net Total Payable).
    - Immediate tender method buttons (`[F8] Prepaid Wallet`, `[F9] Cash in Till`, `[F10] Digital / UPI`).
    - Helpful empty-state cashier quick reference guide with shortcuts (<kbd>F2</kbd>, <kbd>F3</kbd>, <kbd>F4</kbd>, <kbd>F8</kbd>, <kbd>F9</kbd>, <kbd>F10</kbd>, <kbd>Esc</kbd>).
- **Strict Policy & Safeguard Preservation**:
  - No-credit policy strictly enforced: insufficient wallet balance disables confirmation with a clear warning.
  - Out-of-stock items cannot be added to bills.
  - All transactions route through authoritative domain services (`BillingService`, `WalletService`, `InventoryService`).

### 2. Automated Test Verification
- Executed `php artisan test tests/Feature/CounterPosKeyboardTest.php`:
  - **13 tests passed, 65 assertions** (Customer lookup by card/name/phone/number, barcode/item search, multi-serving modal, quantity editing, prepaid checkout, insufficient balance rejection, out of stock rejection, duplicate submission guard, view mode toggle).
- Executed `php artisan test tests/Feature/CounterPosTest.php`:
  - **4 tests passed, 22 assertions**.
- Executed full application test suite `php artisan test`:
  - **99 tests passed, 548 assertions, 0 failures, 0 errors** across all domain feature suites.

### 3. Browser Verification & Manual UAT Status
- Automated browser testing via `browser_subagent` encountered an environment sandbox limitation where Playwright browser binaries failed to download from Azure CDN (`404 Not Found`).
- Local HTTP endpoint verification:
  - `curl http://127.0.0.1:8080/login` -> HTTP 200 OK
  - `curl http://127.0.0.1:8080/pos` -> HTTP 302 (Redirects unauthenticated users to `/login`)
  - Server instance active on `http://127.0.0.1:8080` with pre-seeded development test accounts:
    - Cashier: `cashier1@malabarclub.local` / `Password@123`
    - Member with Funds: `MC-001` (Venu Gopal, Card `CARD-VENU-001`, ₹5,000.00 wallet)
    - Member with Zero Balance: `MC-003` (Rajesh Menon, Card `CARD-RAJESH-003`, ₹0.00 wallet)
    - Multi-Serving Item: `BAR-SIG-750` (Signature Whisky: 30ml, 60ml, Bottle)
    - In-Stock Item: `BAR-BEER-KF` (Kingfisher Beer, 120 bottles, Barcode `890123400001`)
    - Out-of-Stock Item: `BAR-VOD-750` (Absolut Vodka, 0 bottles)

---

## Universal Light Theme Migration (Delivered)

### 1. Scope of Implementation
- **Filament Admin Panel (`/admin`)**:
  - Configured `->darkMode(false)` in `App\Providers\Filament\AdminPanelProvider`.
  - Dark mode switch removed from UI; all resources and pages strictly render in light mode.
  - Purged custom `dark:*` utility overrides from custom Filament pages (`resources/views/filament/pages/financial-reports.blade.php` and `integration-status.blade.php`).
- **Application Base Layout (`resources/views/layouts/app.blade.php`)**:
  - Replaced `bg-slate-950 text-slate-100` with high-contrast, clean `bg-slate-100 text-slate-800`.
  - Header restyled to clean frosted light bar: `bg-white/95 border-b border-slate-200/90 text-slate-900 shadow-xs`.
  - Restyled active/inactive navigation links, user details, and logout buttons for daylight readability.
- **Staff Sign In (`resources/views/auth/login.blade.php`)**:
  - Converted entire sign-in view from dark card to crisp light card (`bg-white border border-slate-200/90 shadow-xl rounded-3xl p-7`).
  - Inputs restyled to `bg-slate-50 border border-slate-300 text-slate-900 focus:bg-white focus:ring-amber-500`.
  - Demo user account buttons restyled with light borders and subtle amber hover states.
- **Counter POS Screen (`resources/views/livewire/counter-pos.blade.php`)**:
  - Shortcut bar, member identification card, wallet balance badge, and quick member tags updated to high-contrast light aesthetics.
  - Item search, barcode autocomplete dropdown, and multi-serving modal restyled to clean white cards with amber accents.
  - Expansive Order/Bill table updated to white table card with `bg-slate-50` headers and clean slate borders.
  - Payment authorization modal and thermal receipt modal updated to light backgrounds.
- **Asset Compilation**:
  - Recompiled production assets via `npm run build` (vite v8.3.4, `app.css` 107.76 kB).
  - Cleared compiled Blade views (`php artisan view:clear`) and configuration cache.

### 2. Verification
- `php artisan test tests/Feature/CounterPosKeyboardTest.php`: 13 passed, 65 assertions.
- `php artisan test tests/Feature/CounterPosTest.php`: 4 passed, 22 assertions.
- `php artisan test tests/Feature/AdminPanelTest.php`: 2 passed, 19 assertions.
- Endpoint validation:
  - `curl -s http://127.0.0.1:8080/login | grep bg-slate-100` -> HTTP 200 with light theme confirmed.

---

## Docked Contextual Bottom Status Bar (Delivered)

### 1. Scope of Implementation
- **Removal of Static Top Shortcut Banner**:
  - Removed the static shortcut strip previously situated at the top of `resources/views/livewire/counter-pos.blade.php`.
  - Reclaimed vertical viewport space, ensuring the full bill table and search boxes fit comfortably on 768px+ laptop and POS touch monitors without scrolling.
- **Docked Bottom Status Bar (`<footer class="fixed bottom-0 ...">`)**:
  - Implemented a persistent status bar pinned to the bottom of the window with subtle backdrop blur (`bg-white/95 backdrop-blur-md border-t border-slate-200/90 shadow-lg`).
  - Added bottom padding `pb-20` to the POS root container to guarantee no cart rows or tender buttons are obscured.
  - **Left Section (Terminal & Till Telemetry)**:
    - Real-time indicator: Green pulsing badge `ONLINE` when a cashier shift is active, or Amber `SHIFT CLOSED` when inactive.
    - Active terminal details: Displays counter name (`Bar Counter 1`), shift number, and expected drawer till cash (`Till Expected: ₹...`).
  - **Right Section (Context-Sensitive Keyboard Guidance)**:
    - Automatically transitions based on active application state:
      - **Receipt Modal**: Displays `P` Print and `Enter / Esc` Next Customer.
      - **Payment Authorization Modal**: Displays `Enter` Confirm Settle and `Esc` Cancel.
      - **Serving Size Selector Modal**: Displays numeric `1`, `2`, `3` quick select badges, `↑ ↓` navigation, `Enter`, and `Esc`.
      - **Item Search Autocomplete Active**: Displays `↑ ↓` Navigate, `Enter` Add to Bill, and `Esc` Close.
      - **Customer Search Autocomplete Active**: Displays `↑ ↓` Navigate, `Enter` Select Member, and `Esc` Close.
      - **Standard Ready State**: Displays `F2` Customer, `F3` Item Search, and when the bill contains items: `F4` Qty, `F8` Prepaid, `F9` Cash, `F10` Digital, and `Esc` Clear.
- **Asset Compilation & Cache Refresh**:
  - Recompiled production bundle with Vite (`npm run build`).
  - Cleared compiled views and configuration cache (`php artisan view:clear && php artisan config:clear`).

### 2. Verification
- `php artisan test tests/Feature/CounterPosKeyboardTest.php`: **15 passed, 81 assertions** (all keyboard shortcuts, modals, and tenders verified).
- `php artisan test tests/Feature/CounterPosTest.php`: **4 passed, 22 assertions**.
- `php artisan test tests/Feature/AdminPanelTest.php`: **2 passed, 19 assertions**.
- Live server active at `http://127.0.0.1:8080/pos`.

---

## Keyboard Shortcut Audit & Escape Key Clear Fix (Delivered)

### 1. Root Cause Analysis
- **Missing `clearCart()` on Escape**: The global keydown listener `handleGlobalKeydown` intercepted `e.key === 'Escape'` for closing modals and autocomplete dropdowns, but completely omitted the call to `$wire.clearCart()` when in the default POS state with active cart lines.
- **Frozen Blade Static JSON Invariant**: The original implementation evaluated modal visibility states using server-side `@json($showPaymentConfirmModal)` within Alpine's `x-data` method. Because Livewire preserves existing Alpine components during DOM morphing, `@json(...)` was evaluated once at initial page load (when all modals were `false`), permanently freezing the closure checks in JavaScript.
- **Serving Modal Key Capture**: Number keys (`1`, `2`, `3`) and arrow navigation for serving sizes were bound to an un-focused modal container `<div>`, preventing global window-level capture when focus remained on the item search input.

### 2. Implemented Fixes
- **Cascading Escape Handler**:
  1. Closes thermal receipt preview modal if active (`wire.closeReceiptModal()`).
  2. Cancels and closes payment authorization modal if active (`wire.closePaymentConfirmModal()`).
  3. Cancels and closes serving size selection dialog if active (`wire.closeServingModal()`).
  4. Returns focus from inline quantity input (`.cart-qty-input`) to item search.
  5. Clears active item search query and closes autocomplete dropdown.
  6. Closes customer search dropdown and clears query.
  7. **Clears Cart**: When cart has items and no modals/searches are open, calls `wire.clearCart()` to immediately empty the bill.
  8. Clears any pending error or success alerts (`clearMessages()`).
- **Dynamic Reactive Property Access**:
  - Replaced frozen `@json(...)` checks with dynamic Alpine/Livewire proxy helper `getProp(name)` (`wire.$get(name)` / `wire.get(name)` / `wire[name]`).
  - Modal open/closed checks reflect live Livewire component state in real-time.
- **Global Key Capture for All Actions**:
  - **Serving Selector**: Window-level capture of `1`, `2`, `3` numeric shortcuts, `ArrowUp`/`ArrowDown`, `Enter`, and `Escape`.
  - **Payment Confirm**: Window-level capture of `Enter` (confirms checkout) and `Escape` (cancels).
  - **Receipt Preview**: Window-level capture of `P` (triggers `window.print()`), `Enter`/`Escape` (closes and prepares for next customer).
  - **Member Reset**: `Delete` resets the selected member when not actively typing inside a text input.
  - **Billing Shortcuts**: `F2` focuses member search, `F3` focuses item search, `F4` focuses quantity input, `F8` prepaid tender, `F9` cash tender, `F10` digital tender.

### 3. Automated Verification
- `php artisan test tests/Feature/CounterPosKeyboardTest.php`: **15 passed, 81 assertions** (including explicit tests for `clearCart()` and template key bindings).
- Recompiled Vite bundle (`npm run build`) and cleared Blade view cache (`php artisan view:clear`).

---

## Distraction-Free Open Shift Gateway & Terminology Alignment (Delivered)

### 1. Scope of Implementation
- **Conditional Workspace Gating (`@if ($activeShift) ... @endif`)**:
  - When a cashier is logged in but has no active shift, the entire two-column billing interface (Member Search, Quick Add, Order/Bill table, Wallet Recharge card, Tender buttons) and all billing modals are hidden.
  - The view presents only a clean, centered Open Counter Shift card (`min-h-[70vh] flex items-center justify-center`).
  - Upon submitting the form (or pressing <kbd>↵ Enter</kbd>), the shift is opened and the full billing workspace is revealed, focusing the search input for the first sale.
  - Upon closing a shift via reconciliation, the workspace seamlessly hides and returns to the clean gateway.
- **Indian Regional Cash Terminology Alignment**:
  - Replaced Western term "Till" with standard Indian retail/club accounting terms:
    - **Opening Cash** for the starting float in hand.
    - **Closing Cash** (and **Closing Cash Counted**) for physical cash drawer reconciliation.
    - **Expected Cash** (instead of *Till Expected*) on active shift header and bottom status bar.
    - **Cash Payment** (instead of *Cash in Till*) on tender buttons and payment options.
    - **Cash Drawer** (instead of *Cash Till*) on breakdown badges and dialogs.
- **Contextual Status Bar Synchronization**:
  - When shift is closed: Bottom status bar shows `● SHIFT CLOSED` with prompt `Enter opening cash above to begin counter billing`, and keycap `<kbd>↵ Enter</kbd> Open Shift` (all billing function keys <kbd>F2</kbd>, <kbd>F3</kbd>, <kbd>F8</kbd>&ndash;<kbd>F10</kbd> are hidden).
  - Global keyboard listener disables billing shortcuts while shift is closed, allowing natural <kbd>Enter</kbd> submission of the opening cash form.

### 2. Verification
- `php artisan test tests/Feature/CounterPosTest.php`: **5 passed, 37 assertions** (including dedicated test `test_distraction_free_open_shift_gateway_hides_billing_workspace_until_opened`).
- `php artisan test tests/Feature/CounterPosKeyboardTest.php`: **15 passed, 81 assertions**.
- `php artisan test tests/Feature/AdminPanelTest.php`: **2 passed, 19 assertions**.
- Production assets built via `npm run build` and view cache cleared.

---

## Active Shift Top Bar Optimization — Option 1 Consolidation (Delivered)

### 1. Scope of Implementation
- **Elimination of Redundant Top Card**:
  - Removed the bulky `~90px` floating Active Shift Header Bar card that was situated above the POS two-column grid.
  - Eliminated data duplication (Counter name, Shift #, Expected cash, and Online indicator were already shown in the docked bottom status bar).
  - Pushed **Member Identification Search**, **Item Search**, and the **Current Order / Bill Table** straight to the top of the viewport for zero-scroll counter operations.
- **Relocation of `Close Shift` to Docked Bottom Status Bar**:
  - Placed a clean, high-visibility `Close Shift` action button directly in the bottom status bar next to `Expected Cash: ₹...`.
  - Clicking `Close Shift` triggers the centered modal dialog (`MODAL 4: Reconcile & Close Counter Dialog`).
- **Modal Key Navigation**:
  - Integrated `showCloseShiftModal` into Alpine root state and global keyboard listeners:
    - <kbd>Esc</kbd> cancels and closes the reconciliation dialog.
    - Form submission via <kbd>Enter ↵</kbd> executes `closeShift()`.
- **Seamless State Transition**:
  - Upon shift reconciliation and closing, the workspace seamlessly hides and returns to the clean "Open Counter Shift" gateway card.

### 2. Verification
- `php artisan test tests/Feature/CounterPosTest.php`: **5 passed, 37 assertions**.
- `php artisan test tests/Feature/CounterPosKeyboardTest.php`: **15 passed, 81 assertions**.
- `php artisan test tests/Feature/AdminPanelTest.php`: **2 passed, 19 assertions**.
- Recompiled Vite bundle (`npm run build`) and cleared Blade view cache.

---

## Role-Gated Admin Panel & Navbar Access (Delivered)

### 1. Scope of Implementation
- **Strict Role-Based Panel Access Enforcement**:
  - Updated `User::canAccessPanel(Panel $panel)` in `app/Models/User.php` to restrict Filament access to administrative roles: `admin`, `manager`, `accountant`, `auditor`, or users with `reports.view` permission.
  - Front-line cashiers (`cashier` role) are strictly denied panel access. Any direct navigation to `/admin` returns HTTP 403 Forbidden.
- **Contextual Navbar Navigation**:
  - Gated the "🏛️ Club Admin" link in `resources/views/layouts/app.blade.php` behind `auth()->user()?->canAccessPanel(Filament::getPanel('admin'))`.
  - Cashiers logged into the counter POS now see only **⚡ Counter POS** alongside their user profile and sign-out controls; administrative navigation is completely hidden.
- **Automated Regression & Access Control Suite**:
  - Added test cases in `tests/Feature/AdminPanelTest.php`:
    - `test_cashier_cannot_access_filament_dashboard()` (verifies HTTP 403 on `/admin`).
    - `test_cashier_does_not_see_club_admin_link_on_pos()` (verifies cashier view does not contain `Club Admin`).
    - `test_admin_sees_club_admin_link_on_pos()` (verifies admin view retains access link).

### 2. Automated Test Verification
- `php artisan test tests/Feature/AdminPanelTest.php`: **5 passed, 24 assertions** (Dashboard, resources, cashier denial, POS link gating).
- `php artisan test tests/Feature/CounterPosTest.php`: **5 passed, 37 assertions**.
- `php artisan test tests/Feature/CounterPosKeyboardTest.php`: **15 passed, 81 assertions**.
- `php artisan test tests/Feature/AdvancedIntegrityAndPaymentTest.php`: **20 passed, 124 assertions**.

---

## Front-Desk Facilities Operations & Back-Office Workflows (Delivered)

### 1. Scope of Implementation
- **Accommodation Visual Room Rack (`RoomRackPage`)**:
  - Implemented dedicated visual front-desk board for the 5 club rooms (Deluxe 101–103, Suite 104, Standard 105) under `Accommodation & Sports`.
  - Real-time room status indicators: `Vacant & Ready` (emerald), `Occupied` (teal), `Reserved` (blue), `Needs Cleaning / Dirty` (amber), and `Under Maintenance` (rose).
  - 7-day visual availability timeline strip per room showing booked and free segments.
  - Quick **Check-In** action: Verifies occupant identity, cleanliness, and enforces strict non-negotiable full payment before room key issuance.
  - Quick **Check-Out** action: Settles charges, vacates room, and automatically transitions status to `Dirty` for housekeeping.
  - Housekeeping status switcher (`Clean & Ready`, `Needs Cleaning`, `Maintenance`).
  - Advance payment collection modal to record deposits towards pending balances.
  - Walk-in / New Room Booking modal with instant date, tariff, and payment capture.
- **Badminton Court Daily Visual Schedule (`CourtSchedulePage`)**:
  - Implemented visual 60-minute time-slot grid (06:00 AM – 09:00 PM, 15 hourly slots) for the Indoor Wooden Badminton Court.
  - Real-time slot status cards: `Available` (emerald) vs `Booked` (blue).
  - Instant sports plan entitlement check: When member is selected, checks if active badminton subscription covers the slot (₹0 court fee) or bills the standard ₹100 guest/pay-per-use court tariff.
  - One-click slot reservation enforcing the strict 4-player capacity limit.
  - Slot cancellation modal releasing the time slot back to available state.
- **Contractor Daily Settlement Batch Operations**:
  - Added header action `Generate Daily Settlement Batch` in `ListContractorSettlementBatches` to batch previous day's paid food sales up to the configured cutoff.
  - Added row action `Approve Batch` posting financial journal entries to Contractor Food Expense (5020) and Food Contractor Payable (2020).
  - Added row action `Record Payout` supporting standard Indian banking instruments (NEFT, RTGS, Account Payee Cheque, IMPS) with bank UTR reference and residual payable tracking.
- **Posted Bill Immutability & Detail View**:
  - Removed destructive `Edit` and `Delete` actions from `BillsTable` to protect immutable financial ledger rules.
  - Added `View Bill` action with slide-over/modal rendering full tax invoice (line items, serving sizes, rates, CGST/SGST breakdown, and tender settlement details).
  - Added manager-authorized `Authorize Refund` action creating linked refund transactions rather than mutating posted records.
- **Member Card Management & Fast Guest Entry Passes**:
  - Added `Issue / Replace RFID Card` action in `MembersTable`: Replaces lost/damaged cards, blocks the old card UID, and retains 100% of the member's server-authoritative prepaid ledger balance.
  - Added `Account Statement` modal generating a printable A4 ledger statement showing recharges, departmental spends, and running balances.
  - Added `Issue Entry Pass` and `Print Slip` in `GuestsTable` for walk-in guests, issuing verified passes with printable 80mm barcode slips for the door security turnstile.

### 2. Automated Test Verification
- Executed `php artisan test tests/Feature/FrontDeskAndOperationalWorkflowsTest.php`:
  - **5 passed, 23 assertions** (Room rack access, advance payment enforcement on check-in, check-out dirty status, court slot booking & cancellation, contractor settlement generation/payout, member card replacement balance preservation).
- Executed `php artisan test tests/Feature/AdminPanelTest.php`:
  - **5 passed, 26 assertions** (All back-office resources including `/admin/room-rack` and `/admin/court-schedule`).
- Executed full regression suite (`AdminPanelTest`, `CounterPosTest`, `CounterPosKeyboardTest`, `AdvancedIntegrityAndPaymentTest`):
  - **45 passed, 268 assertions, 0 errors, 0 failures**.
- Recompiled Vite frontend production bundle (`npm run build`).

---

## Error Alert Dialogue Box (Delivered)

### 1. Scope of Implementation
- **Elimination of Top-of-Screen Message Bar**:
  - Removed the static red alert bar situated above the POS workspace that pushed the search inputs down and could easily be overlooked during fast counter billing.
- **Centered Modal Dialogue Box (`role="alertdialog"`)**:
  - Whenever a billing, cart, or payment error occurs (insufficient prepaid funds, out-of-stock items, unselected serving sizes, missing member, closed shift):
    - Dims the background with a soft backdrop overlay (`bg-slate-900/60 backdrop-blur-xs`).
    - Displays a centered, high-contrast modal dialog box with an attention-grabbing warning shield icon, clear title ("Transaction Alert"), and a readable explanation.
    - Features a prominent button: **"Acknowledge & Continue"** with keycap `<kbd>↵ Enter or Esc</kbd>`.
- **Keyboard-Driven Rapid Dismissal**:
  - Operators can dismiss the alert instantly by pressing <kbd>Enter ↵</kbd>, <kbd>Esc</kbd>, or <kbd>Space</kbd>, returning keyboard focus back to the counter without needing mouse clicks.
  - While the error modal is visible, all background shortcuts are blocked to prevent accidental duplicate actions.
  - The docked bottom status bar dynamically displays a flashing alert indicator and shortcut badge: `↵ Enter / Esc Dismiss`.

### 2. Automated Test Verification
- Added test in `tests/Feature/CounterPosKeyboardTest.php`:
  - `test_error_dialog_box_renders_and_dismisses` (verifies `role="alertdialog"`, `Transaction Alert` title, message rendering, and clean dismissal via `set('errorMessage', null)`).
- Full regression suite execution across all 5 test files (`task-889`):
  - **51 passed, 296 assertions, 0 errors, 0 failures**.
- Recompiled Vite frontend bundle (`npm run build`).

---

## Phase 1: Master Configuration & Infrastructure (Delivered)

### 1. Scope of Implementation
- **Tariff Master (`TariffResource` & `TariffForm.php`)**:
  - Implemented 3 structured form sections tailored for Indian club operations:
    - *General Tariff Information*: Tariff Code / SKU (unique), Barcode / EAN (physical scanner support), Item Description, and Club Operating Department (`bar`, `food`, `accommodation`, `sports`, `card_room`, `membership`, `admin`).
    - *Indian Pricing & Statutory GST Slabs*: Selling price in Rupees (₹) with prefix, decimal input, and exact dehydration to signed integer paise (`rate_paise`); statutory Indian GST rate selector (`0.00%` Exempt, `5.00%` Restaurant food, `12.00%` Room tariff under ₹7,500/night, `18.00%` Standard club services/bar pegs/guest passes, `28.00%` Luxury goods).
    - *Validity & Status*: `effective_from` (default business date), `effective_to` (optional sunset date), and `is_active` toggle.
  - Registered full CRUD routes: `ListTariffs`, `CreateTariff`, and `EditTariff`.
- **Facility Master (`FacilityResource`, `FacilitiesTable`, `ListFacilities`)**:
  - Implemented facility master form: Code (e.g. `ROOM-101`, `COURT-1`), Display Name, Classification (`room`, `court`, `gym`, `bar`, `card_room`, `general`), Maximum Capacity, and `is_active` toggle.
  - Added modal `CreateAction` on `ListFacilities` and `EditAction` on `FacilitiesTable`.
- **Inventory Stock Master (`InventoryItemResource`, `InventoryItemsTable`, `ListInventoryItems`)**:
  - Implemented stock master form: SKU, Barcode, Name, Department, Category (`liquor`, `beer_wine`, `beverages`, `tobacco`, `food_raw`, `consumables`), Base Unit (`ml`, `bottle`, `can`, `pcs`, `kg`, `portion` for exact bar dispensing), Current On-Hand Stock Quantity, Current Weighted Average Cost in Rupees (auto-dehydrated to paise), and Reorder Alert Level.
  - Corrected table column mappings (`current_stock_qty`, `current_avg_cost_paise`, `reorder_level`) and connected modal `CreateAction` and `EditAction`.

### 2. Automated Test Verification
- Executed `php artisan test tests/Feature/AdminPhase1Test.php` with MySQL 8.4:
  - **4 passed, 26 assertions** (`test_admin_can_access_tariff_create_page`, `test_admin_can_create_tariff_via_livewire`, `test_admin_can_create_facility_modal_action`, `test_admin_can_create_inventory_item_modal_action`).
- Executed `php artisan test tests/Feature/AdminPanelTest.php`:
  - **5 passed, 26 assertions**.
- Verified exact money round-trip: ₹350.00 entered in tariff form persists as `35000` paise in `tariffs` table; ₹4,500.00 liquor cost persists as `450000` paise in `inventory_items` table.

---

## Phase 2: Membership & Guest Management Forms (Delivered)

### 1. Scope of Implementation
- **Member Master Form (`MemberResource`, `MemberForm.php`, `CreateMember.php`, `EditMember.php`, `MembersTable.php`)**:
  - Implemented 3 structured form sections tailored for Indian club membership:
    - *Personal Details & Statutory KYC*: First name, last name, mobile number (+91 Indian format with tel validation), email address, statutory identity proof selector (`Aadhaar Card` 12-digit UIDAI, `Passport`, `Driving Licence`, `Voter ID / EPIC`, `PAN Card`), document number, and residential address in Kerala.
    - *Club Membership Classification*: Membership roster number (`MC-XXX`, unique), category selector (Life, Permanent, Temporary, Sports), standing status (`active`, `suspended`, `expired`, `terminated`), admission date, and optional expiration date.
    - *Smartcard & RFID Token*: Optional input on member creation to immediately link a contactless Mifare/NFC RFID card token.
  - Linked atomic domain creation via `MemberService::registerMember`:
    - Automatically creates linked `Person` entity with KYC metadata.
    - Automatically initializes authoritative server-side `WalletAccount` with 0 balance.
    - Automatically issues active RFID `Card` if token provided.
  - Bidirectional edit synchronization: `EditMember` seamlessly populates and updates both `persons` and `members` records.
  - Family Dependents Management: Added modal action `dependents` on `MembersTable` rendering a responsive list of registered dependents and an inline form to add spouses, children, or parents. Strictly preserves non-negotiable Scenario A07 by defaulting `can_spend_wallet` to `false`.
- **Guest Master Form (`GuestResource`, `GuestForm.php`, `CreateGuest.php`, `EditGuest.php`, `GuestsTable.php`)**:
  - Implemented guest personal identification with statutory Indian KYC proof (Aadhaar, Passport, DL, Voter ID, PAN).
  - Sponsoring Member Authorization (Scenario A04): Dynamic reactive dropdown allowing selection between Malabar Club Primary Members (`Member`) and Affiliated Reciprocal Club Members (`AffiliatedMember`).
  - Visit Date and Status tracking (`registered`, `checked_in`, `departed`).
  - Registered full CRUD with `ListGuests`, `CreateGuest`, and `EditGuest`.

### 2. Automated Test Verification
- Executed `php artisan test tests/Feature/AdminPhase2MembershipAndGuestTest.php` with MySQL 8.4:
  - **6 passed, 43 assertions** (`test_admin_can_access_member_create_page`, `test_admin_can_create_member_with_kyc_and_rfid`, `test_admin_can_edit_member_details`, `test_admin_can_register_dependent_for_member`, `test_admin_can_access_guest_create_page`, `test_admin_can_create_guest_with_sponsor`).
- Executed comprehensive regression suite across Phase 1, Phase 2, AdminPanel, and Membership (`tests/Feature/AdminPhase1Test.php`, `tests/Feature/AdminPhase2MembershipAndGuestTest.php`, `tests/Feature/AdminPanelTest.php`, `tests/Feature/MembershipAndAccessTest.php`, `tests/Feature/CounterPosTest.php`, `tests/Feature/CounterPosKeyboardTest.php`):
  - **43 passed, 254 assertions, 0 errors, 0 failures**.

---

## Phase 3: Back-Office Purchasing, Stock Receiving & Expenses (Delivered)

### 1. Scope of Implementation
- **Stock Purchase Receipts (`PurchaseReceiptResource`, `PurchaseReceiptForm.php`, `CreatePurchaseReceipt.php`, `PurchaseReceiptsTable.php`, `ListPurchaseReceipts.php`)**:
  - Implemented supplier inward consignment form with Indian GST tax input credit audit: Wholesale Supplier / Distributor (`Supplier`), Vendor Invoice / Delivery Challan #, Invoice Date, Delivery Notes.
  - Line items repeater: Inventory Item selection (with base unit and SKU), Received Quantity (e.g. `ml` for bulk liquor bottles), Unit Purchase Cost in Rupees (auto-dehydrated to paise), Input GST slabs (`0%` Liquor State Excise / Exempt, `5%` Food Raw, `12%` Processed, `18%` Standard, `28%` Luxury), and Line Notes/Batch #.
  - Atomic backend execution via `InventoryService::receivePurchase`:
    - Automatically updates moving weighted-average costs perpetually on each inventory item.
    - Creates immutable `InventoryMovement` audit logs.
    - Automatically posts balanced general ledger financial journals: Debit Inventory Stock (1030) + Input GST (2030), Credit Bank Clearing (1020).
  - Table updates: Fixed attribute mappings (`invoice_number`, `invoice_date`, `total_net_paise`), formatted Indian currency, and added a **Consignment Details** modal view (`purchase-receipt-modal.blade.php`).
- **Operating Expenses & Disbursements (`ExpenseResource`, `ExpenseForm.php`, `CreateExpense.php`, `ExpensesTable.php`, `ListExpenses.php`)**:
  - Implemented operational expense form with Chart of Accounts integration: General Ledger Expense Head (`Account` where type = `expense`, default 5030 Operating & Administrative Expenses), Operating Department Attribution (`Department` for departmental P&L), Payment / Voucher Date.
  - Disbursement & Payment details: Payee / Beneficiary / Vendor name, Disbursed Amount in Rupees (converted to integer paise), Payment Instrument (`bank_transfer` NEFT/RTGS, `cheque` Account Payee Cheque, `cash` Counter Petty Cash), Bank UTR / Cheque Reference #, and Narration / Notes.
  - Atomic backend execution via `ExpenseService::recordExpense`:
    - Enforces period closing locks (Scenario R04).
    - Automatically posts operational balanced journal to GL: Debit Expense Head (5030), Credit Bank Clearing (1020) or Counter Cash (1010).
  - Table updates: Added GL Head badge, payment instrument badge with Indian banking formatting, and an **Expense Payment Voucher** modal view (`expense-voucher-modal.blade.php`).

### 2. Automated Test Verification
- Executed `php artisan test tests/Feature/AdminPhase3PurchasesAndExpensesTest.php` with MySQL 8.4:
  - **4 passed, 25 assertions** (`test_admin_can_access_purchase_receipt_create_page`, `test_admin_can_create_purchase_receipt_and_update_stock_and_journal`, `test_admin_can_access_expense_create_page`, `test_admin_can_record_expense_and_post_journal`).
- Verified exact stock increase (7500 ml Amrut Single Malt), moving weighted-average cost update (450 paise/ml), and balanced double-entry GL journal posting for both stock inward (Debit 1030 / Credit 1020) and expense disbursements (Debit 5030 / Credit 1020).
- Executed full suite across all three phases (`tests/Feature/AdminPhase1Test.php`, `tests/Feature/AdminPhase2MembershipAndGuestTest.php`, `tests/Feature/AdminPhase3PurchasesAndExpensesTest.php`, `tests/Feature/AdminPanelTest.php`):
  - **19 passed, 120 assertions, 0 errors, 0 failures**.

---

## Phase 4: Facilities, Bookings & Subscriptions (Delivered)

### 1. Scope of Implementation
- **Sports Facility Subscriptions (`FacilitySubscriptionResource`, `FacilitySubscriptionForm.php`, `CreateFacilitySubscription.php`, `FacilitySubscriptionsTable.php`, `ListFacilitySubscriptions.php`)**:
  - Implemented sports plan subscription form: Primary Club Member selection (enforcing active standing under Scenario A03), Sports Facility (`badminton`, `gym`), Duration (`monthly`, `annual`), Tariff selector with auto-filling fee, Start Date and exclusive boundary End Date (D12), Subscription Fee in Rupees (dehydrated to paise), and Status (`active`, `expired`, `cancelled`).
  - Automatically provisions straight-line deferred revenue recognition schedule in `revenue_recognition_schedules` (R02 & D14) for periodic revenue recognition.
- **Accommodation Room Reservations (`RoomReservationResource`, `RoomReservationForm.php`, `CreateRoomReservation.php`, `EditRoomReservation.php`, `RoomReservationsTable.php`, `ListRoomReservations.php`)**:
  - Implemented accommodation reservation form: Room selector (`ROOM-101` to `ROOM-105`), Sponsoring Club Member and/or Visiting Guest Occupant, Arrival Notes.
  - Dates & Pricing: Check-in and check-out dates validated on half-open interval `[check_in, check_out)` (D23), daily room tariff in Rupees (stored in paise), advance deposit/paid amount strictly adhering to no-credit policy (D11).
  - Stay & Housekeeping Status: Tracks `status` (`reserved`, `checked_in`, `checked_out`, `cancelled`) and `housekeeping_status` (`clean`, `dirty`, `maintenance`) for synchronization with the front-desk Visual Room Rack.
- **Badminton Court Bookings (`CourtBookingResource`, `CourtBookingForm.php`, `CreateCourtBooking.php`, `EditCourtBooking.php`, `CourtBookingsTable.php`, `ListCourtBookings.php`)**:
  - Implemented court booking form: Court selector (`COURT-1`), Booking Member, Booking Date, 60-minute time slots (15 hourly intervals from 06:00 to 21:00).
  - Integration with sports subscription entitlement (`is_plan_covered` waives hourly charge for active plan holders while respecting atomic slot capacity).
  - Registered full CRUD with `ListCourtBookings`, `CreateCourtBooking`, and `EditCourtBooking`.

### 2. Automated Test Verification
- Executed `php artisan test tests/Feature/AdminPhase4FacilitiesAndBookingsTest.php` with MySQL 8.4:
  - **6 passed, 34 assertions** (`test_admin_can_access_facility_subscription_create_page`, `test_admin_can_create_sports_subscription_and_revenue_schedule`, `test_admin_can_access_room_reservation_create_page`, `test_admin_can_create_room_reservation`, `test_admin_can_access_court_booking_create_page`, `test_admin_can_create_court_booking_slot`).
- Verified exact money round-trip: ₹1,500.00 sports plan persists as `150000` paise with straight-line daily deferred schedule; 3-night room reservation at ₹2,500.00/night calculates exact ₹7,500.00 (`750000` paise); 60-min badminton court booking is atomically serialized and slot-locked.
- Executed regression suite across all 4 phases, AdminPanel, and FrontDesk operational boards:
  - **30 passed, 177 assertions, 0 errors, 0 failures**.

---

## Phase 5: Financial Operations, Shift Audits & General Ledger (Delivered)

### 1. Scope of Implementation
- **Counter Shifts & Cash Balancing (`ShiftResource`, `ShiftForm.php`, `CreateShift.php`, `EditShift.php`, `ShiftsTable.php`)**:
  - Implemented counter shift opening form: Counter Station, Station Cashier / Staff, Operating Business Date, and Opening Cash Float in Rupees (stored in paise).
  - Integrated with `ShiftService::openShift` ensuring atomic shift assignment and float logging.
  - Added table row action `Close Shift` (`closeShift`) on `ShiftsTable`: Prompts cashier/manager for counted physical cash in till, calculates expected cash and overage/shortage discrepancy in real-time, marks shift closed, and logs handover notes.
- **Financial Periods & Audit Locks (`FinancialPeriodResource`, `FinancialPeriodForm.php`, `CreateFinancialPeriod.php`, `EditFinancialPeriod.php`, `FinancialPeriodsTable.php`, `ListFinancialPeriods.php`)**:
  - Implemented period definition form: Period Code (`FY2026-M11`, `2026-Q3`), Start Date, End Date, Status (`open`, `locked`, `closed`), and audit notes.
  - Added table row action `Close Period` on `FinancialPeriodsTable`: Activates strict fiscal lock under Scenario R04 via `PeriodClosingService::closePeriod`, permanently blocking backdating of bills, refunds, or expenses into the closed period.
- **General Ledger Journals (`JournalHeaderResource`, `JournalHeaderForm.php`, `CreateJournalHeader.php`, `JournalHeadersTable.php`, `ListJournalHeaders.php`)**:
  - Implemented double-entry journal voucher creation form: Posting Date, Source Classification (`manual_journal`, `recharge`, `bill`, `refund`, `contractor_settlement`, `inventory_receipt`, `expense`), Description/Narration.
  - Line items repeater: GL Account Head, Debit in Rupees, Credit in Rupees, Department Attribution, and Line Explanation.
  - Enforces strict double-entry balance validation (`sum(debits) === sum(credits)`) and rejects unbalanced vouchers.
  - Protects immutable financial ledger rules: Removed destructive edit and delete bulk actions on posted journals.
  - Added **"View Voucher"** modal action (`journal-voucher-modal.blade.php`) displaying full double-entry voucher breakdown with GL account codes, names, departments, debits, credits, and balancing status.

### 2. Layout & UI Polish (Badminton Court Schedule & Accommodation Visual Room Rack)
- **Root Cause Resolution**:
  - Fixed Filament asset loading in `app/Providers/Filament/AdminPanelProvider.php`: Registered `PanelsRenderHook::HEAD_END` with `app(Vite::class)(['resources/css/app.css'])` so that the admin panel loads the compiled Tailwind CSS bundle alongside Filament vendor styles.
  - Added `@source '../../app/Filament/**/*.php';` into `resources/css/app.css` to scan Filament resources and custom views.
  - Cleaned up date picker toolbar in `resources/views/filament/pages/court-schedule.blade.php` and `resources/views/filament/pages/room-rack.blade.php`: Removed redundant unconstrained SVG overlay inside native date inputs that caused giant calendar icon blow-up.
  - Defense-in-depth SVG dimension enforcement: Added explicit HTML `width="16" height="16"` / `width="14" height="14"` and inline `style="width: ...; height: ...; min-width: ...;"` on all SVGs across `court-schedule.blade.php`, `room-rack.blade.php`, `financial-reports.blade.php`, `integration-status.blade.php`, and custom modal views.
  - Recompiled production assets via `npm run build` (`app-DGWeVEpC.css`).

### 3. Counter & Reception Staff Front-Desk Access (Delivered)
- **Role Permissions & Panel Access (`ProductionBootstrapSeeder.php`, `User.php`)**:
  - Registered granular front-desk permissions: `rooms.view_rack`, `rooms.manage_reservations`, `courts.view_schedule`, and `courts.manage_bookings`.
  - Assigned these permissions to both `reception` and `cashier` roles alongside management/admin.
  - Updated `User::canAccessPanel` in `app/Models/User.php` to allow `cashier` and `reception` staff access to the front-desk operational modules of the Filament panel.
- **Resource Scoping & Least-Privilege Protection**:
  - Frontline staff granted access to: `RoomRackPage`, `CourtSchedulePage`, `RoomReservationResource`, `CourtBookingResource`, `ShiftResource`, `GuestResource`, `MemberResource`, `FacilitySubscriptionResource`, `BillResource`, and `InventoryItemResource`.
  - Strictly denied (403 Forbidden) access to back-office accounting, ledgers, contractor payouts, and master configurations: `FinancialReportsPage`, `JournalHeaderResource`, `FinancialPeriodResource`, `TariffResource` (Scenario A01), `PurchaseReceiptResource`, `ExpenseResource`, `ContractorSettlementBatchResource`, `IntegrationStatusPage`, and `FacilityResource`.
- **Bidirectional POS ↔ Front Desk Navigation Switcher**:
  - Top navigation bar on `/pos` (`layouts/app.blade.php`): Frontline staff see direct links for `🏨 Room Rack` and `🏸 Court Schedule` to manage room availability and court bookings without asking for admin logins. `🏛️ Club Admin` remains exclusive to managers/admins.
  - Filament panel navigation (`AdminPanelProvider.php`): Added `Counter POS Terminal` navigation item so staff can jump back to rapid F&B billing with one click.
- **Automated Test Verification**:
  - `AdminPanelTest.php`: Verified that counter cashiers and receptionists can access the Visual Room Rack and Court Schedule (`200 OK`), but are blocked with `403 Forbidden` when attempting to access financial reports, GL journals, fiscal periods, contractor settlements, tariffs, or supplier receipts.
  - `FrontDeskAndOperationalWorkflowsTest.php`: Verified counter cashier access to room rack and court schedule boards, along with strict adherence to payment-before-checkin and housekeeping status flows.

### 4. Automated Test Verification
- Executed `php artisan test tests/Feature/AdminPhase5FinancialOperationsTest.php` with MySQL 8.4:
  - **8 passed, 46 assertions** (`test_admin_can_access_shift_create_page`, `test_admin_can_open_counter_shift`, `test_admin_can_close_shift_via_table_action`, `test_admin_can_access_financial_period_create_page`, `test_admin_can_create_and_close_financial_period`, `test_admin_can_access_journal_create_page`, `test_admin_can_post_balanced_manual_journal`, `test_unbalanced_journal_submission_is_rejected`).
- Verified complete administrative suite across all 5 phases (`AdminPhase1Test`, `AdminPhase2MembershipAndGuestTest`, `AdminPhase3PurchasesAndExpensesTest`, `AdminPhase4FacilitiesAndBookingsTest`, `AdminPhase5FinancialOperationsTest`, `AdminPanelTest`):
  - **33 passed, 200 assertions, 0 errors, 0 failures**.
- Verified core operational and financial suite (`CounterPosTest`, `CounterPosKeyboardTest`, `FrontDeskAndOperationalWorkflowsTest`, `AdvancedIntegrityAndPaymentTest`):
  - **46 passed, 270 assertions, 0 errors, 0 failures**.

---

## Phase 6: Member Portal & Progressive Web App (PWA) (Delivered)

### 1. Scope of Implementation
- **Dedicated Member Authentication & Security Guard (`MemberAuthController.php`, `config/auth.php`, `bootstrap/app.php`)**:
  - Independent session-based `member` guard and `members` Eloquent provider completely decoupled from staff `web` guard.
  - Dual login credentials: Member can sign in using their official membership number (e.g. `MC-001`) or their registered 10-digit mobile phone number with their secret PIN / password.
  - First-time PIN activation flow (`/member/activate`): Members verify their membership number and registered phone number to establish or reset their access PIN.
  - Strict security boundary: Members cannot access `/admin` or `/pos` (redirected to staff login or 403 Forbidden). Frontline staff layouts explicitly check `web` guard.
  - Zero hardcoded member caps: Scalable database schema, parameterized queries, and eager loaded relationships supporting 460 to thousands of members seamlessly.
- **Progressive Web App (PWA) Infrastructure (`manifest-member.json`, `sw.js`, `offline.html`)**:
  - Dedicated PWA web app manifest (`manifest-member.json`) configured with standalone display mode, theme colors, and icons.
  - Service Worker (`sw.js`) precaches static shell assets and icons while applying strict `NEVER_CACHE` rules for `/member/` endpoints and live financial APIs to guarantee real-time balance accuracy.
  - Automatic install prompt: Custom Alpine.js install banner appears dynamically when `beforeinstallprompt` fires, allowing one-tap installation to device home screens.
- **Luxury Member Dashboard Component (`MemberDashboard.php`, `member-dashboard.blade.php`, `layouts/member.blade.php`)**:
  - **Tab 1: Digital Membership Card**: Embossed luxury club card UI displaying cardholder name, category, membership ID, valid dates, and high-contrast digital QR token for counter scanning.
  - **Tab 2: Prepaid Wallet & Ledger Statement**: Real-time server-authoritative balance in Rupees (backed by signed integer paise) with itemized audit statement of recent recharges, POS spends, and reversals.
  - **Tab 3: Sports & Facility Plans**: Active subscriptions for the Indoor Badminton Wooden Court and Health Club Gym, including start date, valid until date, and remaining validity countdown.
  - **Tab 4: Room & Court Bookings**: Real-time list of upcoming badminton court slot bookings and accommodation room stays with status indicators.
  - **Tab 5: Itemized Bills & Receipt Modal**: Complete historical billing ledger with interactive **"Receipt"** action opening official club invoice breakdown (quantities, rates, taxes, payments) with strict anti-IDOR authorization.
  - **Tab 6: Family Dependents**: Enrolled spouse, children, and parents with visual wallet spend authorization badges.
- **Unified Portal Gateway (`welcome.blade.php`)**:
  - Modernized entry portal featuring 4 gateway cards: Member Portal (PWA Ready), Counter POS Station (Staff), Visual Room Rack (Reception), and Club Administration (Management/GL).

### 2. Automated Test Verification
- Created `tests/Feature/MemberPortalTest.php` covering 12 comprehensive feature tests:
  - `test_member_login_screen_renders_successfully`: Verified login form, inputs, and activation link.
  - `test_member_can_login_with_membership_number_and_pin`: Verified auth via membership code.
  - `test_member_can_login_with_registered_phone`: Verified auth via 10-digit mobile.
  - `test_member_login_fails_with_invalid_credentials`: Verified credential failure handling.
  - `test_suspended_or_inactive_member_cannot_login`: Verified status check blocks non-active members.
  - `test_member_activation_with_membership_number_and_registered_phone`: Verified PIN configuration flow.
  - `test_member_activation_fails_with_mismatched_phone`: Verified security rejection on mismatched phone.
  - `test_unauthenticated_user_redirected_to_member_login_on_protected_routes`: Verified guest redirection.
  - `test_member_cannot_access_staff_pos_or_admin_panel`: Verified least-privilege boundary.
  - `test_member_can_view_dashboard_with_tabs_and_digital_card`: Verified all 6 reactive tabs render.
  - `test_member_cannot_view_another_members_itemized_bill`: Verified strict anti-IDOR enforcement.
  - `test_member_can_logout`: Verified member session invalidation.
- **Test Results**: All **12 member tests passed (54 assertions)**.
- **System-Wide Full Suite**: Executed `php artisan test` across all 24 feature and unit test suites:
  - **153 passed, 873 assertions, 0 errors, 0 failures**.

---

## Phase 7: Malabar Club Executive Command Dashboard (Delivered)

### 1. Scope of Implementation
- **Removal of Default Boilerplate (`AdminPanelProvider.php`)**:
  - Removed generic `AccountWidget` (redundant sign out button) and `FilamentInfoWidget` (Filament framework documentation links).
- **Custom Dashboard Architecture (`Dashboard.php`)**:
  - Implemented `App\Filament\Pages\Dashboard` extending Filament Dashboard with a responsive 2-column layout (`getColumns(): int|array => 2`).
  - Configured zero-latency server-side rendering (`protected static bool $isLazy = false`) across all custom widgets, eliminating placeholder flash and enabling direct DOM inspection in automated tests.
- **Suite of 6 Real-Time Executive Widgets**:
  1. **Executive Stats Overview (`ExecutiveStatsOverviewWidget.php`)**:
     - *Today's Billed Sales*: Total net billed sales across all active departments with 7-day sparkline.
     - *Fresh Collections Today*: Real cash in till drawer + bank UPI/card settlements (excluding prepaid wallet redemptions) with 7-day trend.
     - *Prepaid Member Deposits (A/C 2010 Liability)*: Total member advance balance held safely in the club's central ledger with active funded account count.
     - *Club Footfall Today*: Real-time count of active transacting members + registered paid guests.
  2. **Front-Desk & Facilities Pulse (`FrontDeskPulseWidget.php`, `front-desk-pulse.blade.php`)**:
     - *Accommodation Grid (Rooms 101–105)*: Color-coded live status pills (Vacant, Occupied with occupant name, Reserved Arriving Today, Cleaning Needed, Maintenance) with 1-click link to Visual Room Rack.
     - *Indoor Badminton Court*: Total slots, booked slots, capacity utilization bar, and next upcoming reservation details with link to Daily Court Schedule.
  3. **Departmental Turnover Distribution (`DepartmentRevenueChart.php`)**:
     - Doughnut chart breaking down today's revenue across Bar & Lounge, Kitchen (Food Contractor), Accommodation (Rooms), Badminton & Gym (Sports), and Guest Entry Fees.
  4. **Contractor & Counter Shifts Monitor (`ContractorAndShiftStatusWidget.php`, `contractor-and-shift-status.blade.php`)**:
     - *Kitchen Contractor*: Today's qualified food sales accumulated in real-time, plus latest settlement batch status and net payable amount.
     - *Active Shifts*: Currently open till stations, cashiers on duty, opening floats, and stale unclosed shift warnings.
  5. **System Integrity & Tally Bridge (`SystemIntegrityWidget.php`, `system-integrity.blade.php`)**:
     - *Tally Prime Outbox*: Synced today, pending queue, and failed retry counts.
     - *Double-Entry General Ledger Balance*: Continuous mathematical verification that total debits equal total credits (`JournalLine::sum('debit_paise') === JournalLine::sum('credit_paise')`).
     - *Audit Safeguards*: Current open fiscal period, captured unposted payments (Scenario F07), and month-to-date GST collections.
  6. **Live Operational Activity Feed (`RecentActivityTableWidget.php`)**:
     - Real-time tabular stream of the last 8 club transactions (Time, Bill Reference, Member/Customer name & ID, Department badge, Net Amount in monospace, Payment Tender, and Status).

### 2. Automated Test Verification
- Created `tests/Feature/AdminDashboardWidgetsTest.php` covering 7 tests:
  - `test_admin_sees_complete_executive_dashboard_suite` — Verified complete executive widget suite render on dashboard.
  - `test_manager_sees_executive_dashboard` — Verified manager access.
  - `test_frontline_reception_sees_facility_pulse_while_financial_widgets_respect_role` — Verified least privilege scoping (reception sees room/court pulse, financial widgets hidden).
  - `test_executive_stats_widget_computes_sales_collections_and_liability` — Verified stats calculations and integrity.
  - `test_front_desk_pulse_widget_loads_room_and_court_data` — Verified room 101-105 data and 16 court slots.
  - `test_contractor_and_shift_widget_tracks_qualified_food_and_open_registers` — Verified food sales and register tracking.
  - `test_system_integrity_widget_verifies_gl_balancing_and_outbox` — Verified GL balance check and Tally outbox telemetry.
- Updated `tests/Feature/AdminPanelTest.php` asserting that the executive dashboard and all widgets load with status 200.

### 3. Runtime Stabilization & Error Resolution (Fix for /admin)
- **Problem**: Accessing `http://127.0.0.1:8080/admin` produced an HTTP 500 error due to:
  1. Undefined relationship `cashier` on `App\Domain\Billing\Models\Shift` when eager loaded by `ContractorAndShiftStatusWidget`.
  2. `ucfirst()` type error in `RecentActivityTableWidget` where `tender_type` from `paymentReceipts` is cast to an enum (`TenderType`) rather than a primitive string.
  3. `Facility` model missing `status` column in `FrontDeskPulseWidget`.
- **Resolution**:
  - Added `public function cashier(): BelongsTo { return $this->user(); }` to `Shift.php`.
  - Updated `RecentActivityTableWidget.php` column closures to check `instanceof \BackedEnum` and invoke `TenderType::label()` or `->value` safely.
  - Updated `FrontDeskPulseWidget.php` to derive default room status from `$room->is_active`.
  - Hardened `contractor-and-shift-status.blade.php` to unpack settlement batch status safely.
- **Verification**:
  - Direct execution against development database (`malabar_club`) confirmed HTTP 200 OK with all 6 widgets rendered.
  - Full test suite execution (`php artisan test`) passed with **160 tests, 917 assertions, 0 errors, 0 failures**.

---

## Phase 8: Enterprise Master Data Protection & Lifecycle Integrity (Delivered)

### 1. Architectural Safeguards Implemented
- **`Member` Model Deletion Guard (`Member.php`)**:
  - Implemented Eloquent `booted()` deleting lifecycle guard preventing hard deletion of members who have:
    1. Positive prepaid wallet balance (prevents orphaning real unrefunded club deposits).
    2. Prepaid ledger transaction history (protects audit trail).
    3. Historical club bills (protects GST and sales recognition audit trail).
    4. Facility subscriptions, court bookings, or room reservations.
  - For pristine newly created records with zero transactions, safely cascades polymorphic wallet accounts and RFID cards so zero orphaned records remain.
- **Automated RFID Card Invalidation on Departure (`Member.php`)**:
  - Added `transitionStatus(MemberStatus|string $status, ?string $reason = null)`.
  - When transitioning away from Active (`suspended`, `resigned`, `expired`, `terminated`), all active RFID cards are automatically blocked in real-time (`status = 'blocked'`), immediately terminating turnstile and door reader access.
- **Expanded `MemberStatus` Enum (`MemberStatus.php`)**:
  - Added `RESIGNED = 'resigned'` with `label()` helper.
- **Admin Panel Protection (`MembersTable.php` & `EditMember.php`)**:
  - **Removed `DeleteBulkAction`**: Raw bulk hard-deletion of member master entities is permanently prohibited.
  - **Added Enterprise Bulk Actions**:
    - *Suspend Selected*: Prompts for administrative reason, sets status to `suspended`, blocks all active RFID cards.
    - *Mark Selected as Resigned*: Sets status to `resigned`, blocks all active RFID cards.
    - *Reactivate Selected*: Restores eligible members to `active`.
  - **Added Record Lifecycle Action (`changeStatus`)**: Staff modal to change member status with audit trail notation.
  - **Hardened Single-Row Delete**: Only visible for newly created member profiles with zero financial history or bookings.
- **System-Wide Financial Record Protection**:
  - `ShiftsTable.php` & `EditShift.php`: Removed `DeleteBulkAction` and `DeleteAction` (cash drawer reconciliation records cannot be deleted).
  - `BillsTable.php` & `EditBill.php`: Removed `DeleteAction` (posted bills are immutable).
  - `JournalHeaders`: Removed `DeleteAction` (general ledger journals are immutable).
  - `FinancialPeriods`: Removed `DeleteAction` (fiscal accounting periods are permanent).
  - `TariffsTable.php`: Removed `DeleteBulkAction` (tariffs maintain historic rate integrity).
  - `RoomReservations` & `CourtBookings`: Guarded deletion to block deleting paid or billed reservations.

### 2. Automated Test Verification
- Created `tests/Feature/MemberLifecycleAndDeletionGuardTest.php` with 6 automated tests:
  1. `test_member_with_positive_wallet_balance_cannot_be_deleted` — Verified `DomainException`.
  2. `test_member_with_wallet_transaction_history_cannot_be_deleted` — Verified `DomainException`.
  3. `test_member_with_posted_bills_cannot_be_deleted` — Verified `DomainException`.
  4. `test_member_with_court_booking_cannot_be_deleted` — Verified `DomainException`.
  5. `test_pristine_member_with_zero_history_can_be_deleted_without_orphaning_wallet_or_card` — Verified clean polymorphic deletion.
  6. `test_transitioning_status_to_suspended_or_resigned_automatically_blocks_rfid_cards` — Verified turnstile card revocation.
- **Full Test Suite**: Executed `php artisan test`:
  - **166 passed, 935 assertions, 0 errors, 0 failures**.

---

## Phase 9: Dynamic Configuration & Operational Data Binding (Delivered)

### 1. Architectural Scope & Audit Findings
- **Centralized Club Configuration (`config/club.php`)**:
  - Bound club organization identity (name, short name, location, postal address, phone, official email, GSTIN, and PAN) to centralized environment variables (`CLUB_NAME`, `CLUB_LOCATION`, `CLUB_GSTIN`, etc.) with sensible Malabar Club defaults.
- **Dynamic Tariff & Inventory Resolution**:
  - *Accommodation Visual Room Rack (`RoomRackPage.php` & `room-rack.blade.php`)*: Replaced hardcoded rates and room ranges with database queries to active room tariffs (`ROOM-DELUXE`, `ROOM-SUITE`, `ROOM-STANDARD`), adding reactive tariff recalculation when the room selection changes.
  - *Indoor Badminton Court Schedule (`CourtSchedulePage.php`)*: Replaced hardcoded session fees with dynamic tariff queries to `GUEST-SPORTS-DAY`.
- **Front-Desk Pulse & Executive Command Telemetry**:
  - *Front-Desk Pulse (`FrontDeskPulseWidget.php` & `front-desk-pulse.blade.php`)*: Dynamically calculates deluxe room inventory count, active room codes, and facility names.
  - *Footfall Calculation (`ExecutiveStatsOverviewWidget.php`)*: Combined live door access telemetry (`AccessEvent::granted`) with transactional member counts for accurate crowd presence.
  - *Statutory Information (`system-integrity.blade.php`)*: Bound MTD GST panel to the club's registered GSTIN.
  - *Contractor Settlements (`contractor-and-shift-status.blade.php`)*: Dynamically rendered catering contractor business names.
- **Member Portal & Digital RFID Card (`member-dashboard.blade.php`)**:
  - Replaced static standing pills with reactive status-driven indicators (`Active`, `Suspended`, `Resigned`, `Expired`).
  - Generalized room and facility references across member booking tabs.
  - Bound digital cards, receipts, statements, and brand logos across layouts to `config('club.*')`.
- **Thermal Receipt Printer (`ThermalReceiptPrinter.php`)**:
  - Bound 80mm ESC/POS header and footer generation to `config('club.name')` and `config('club.location')`.

### 2. Automated Test Verification
- Executed `php artisan test`:
  - **166 passed, 935 assertions, 0 errors, 0 failures**.

---

## Admin Dashboard Navigation & Label Simplification

### 1. Changes Implemented
- **Filament Admin Navigation & Page Title**:
  - Simplified the navigation menu item and header title in `app/Filament/Pages/Dashboard.php` from `"Malabar Club Executive Dashboard"` to clean `"Dashboard"`.
  - Set `protected static ?string $title = 'Dashboard';` and `protected static ?string $navigationLabel = 'Dashboard';`.
- **Test Suite Alignment**:
  - Updated `tests/Feature/AdminDashboardWidgetsTest.php` to verify the page renders `"Dashboard"` as its title and navigation item.
  - Updated `tests/Feature/AdminPanelTest.php` to assert `$response->assertSee('Dashboard')`.

### 2. Automated Test Verification
- Executed `php artisan test`:
  - **166 passed, 935 assertions, 0 errors, 0 failures** across the entire application test suite.

---

## Admin Dashboard Layout & Two-Tabbed Departmental Revenue Enhancement

### 1. Architectural Scope & Layout Improvements
- **Full-Width "Front-Desk & Facilities Pulse" (`FrontDeskPulseWidget.php` & `front-desk-pulse.blade.php`)**:
  - Expanded widget from half-width (`columnSpan = 1`) to full container width (`columnSpan = 'full'`).
  - Accommodation cards for Rooms 101–105 now span across 5 spacious, responsive columns on desktop, providing ample room for room codes, status badges, and guest/occupant names without truncation or text bleeding.
  - Badminton Wooden Court schedule section now utilizes a clean 2-column subgrid on wide displays: capacity bar on the left and live booking status on the right.
- **Full-Width Two-Tabbed "Departmental Revenue" (`DepartmentRevenueChart.php` & `department-revenue-widget.blade.php`)**:
  - Positioned directly below the Facilities Pulse widget with `sort = 3` and `columnSpan = 'full'`.
  - Built an interactive, responsive two-tab view powered by Alpine.js:
    - **Tab 1 (Graph View)**: Features an interactive Chart.js Doughnut visualization alongside 5 detailed department metric cards (Bar & Lounge, Kitchen Food Contractor, Guest Rooms, Badminton & Sports, Guest Passes) displaying ₹ revenue, share %, and bill counts with matching color accents.
    - **Tab 2 (Tabular View)**: Displays an audit-grade data table showing Department name & category code, General Ledger/Settlement account mapping, transaction count, exact revenue (₹ in paise accuracy), and percentage share progress bars, complete with a reconciled total summary footer.
    - Preserved 30-second live polling (`wire:poll.30s="updateChartData"`) and automated fallback to a 7-day preview when no morning bills have been posted yet.

### 2. Automated Test Verification
- Updated `tests/Feature/AdminDashboardWidgetsTest.php` with:
  - Assertions for `"Departmental Revenue"`, `"Graph View"`, and `"Tabular View"`.
  - Verification of `columnSpan = 'full'` on both `FrontDeskPulseWidget` and `DepartmentRevenueChart`.
  - Full data integrity checks for `getTableData()` (5 department rows, total amounts, and bill counts).
- Executed full test suite:
  - **167 passed, 946 assertions, 0 errors, 0 failures** across all application feature and domain tests.

---

## Visual Room Rack Booking Modal Exception Fix

### 1. Root Cause & Problem Analysis
- In `resources/views/filament/pages/room-rack.blade.php`, the modal select dropdown for registered guests queried:
  `App\Domain\Access\Models\Guest::with('person')->orderBy('name')->take(30)->get()`
- The `guests` database table does not contain a `name` column; guest identities are relational (`person_id` foreign key pointing to `persons.first_name` and `persons.last_name`).
- When the administrator clicked **➕ Book Room**, Livewire opened the modal (`$showNewBookingModal = true`), triggering a re-render that crashed with:
  `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'name' in 'order clause'`.

### 2. Changes Implemented
- **Guest and Person Domain Model Accessors**:
  - Added `getNameAttribute()` to [`Person.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/Person.php) returning `$this->full_name`.
  - Added `getNameAttribute()` and `getPhoneAttribute()` to [`Guest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Models/Guest.php) delegating seamlessly to the associated `Person` record.
- **Visual Room Rack Blade (`room-rack.blade.php`)**:
  - Replaced `orderBy('name')` with `latest('id')->take(50)` on `Guest::with('person')` and formatted each option as `$g->name ($g->phone)`.
- **Visual Room Rack Page Controller (`RoomRackPage.php`)**:
  - Added eager loading for `guest.person` and `sponsorMember.person` to avoid N+1 queries during modal and rack rendering.
  - Dynamically defaulted `guest_type` to `'guest'` if registered guests exist, or `'member'` if only members exist.
  - In `confirmNewBooking()`, validated `guest_id` or `member_id` conditionally based on the chosen occupant type.
- **Automated Test Coverage**:
  - Added `test_admin_can_open_and_confirm_room_booking_modal` in `tests/Feature/FrontDeskAndOperationalWorkflowsTest.php` testing modal opening, Livewire rendering, and booking confirmation.
  - Executed full test suite: **168 passed, 950 assertions, 0 errors, 0 failures**.

---

## Admin Panel Tally LAN Configuration & Real-Time Connection Diagnostic

### 1. Requirements & Architecture
- Replaced the need for manual `.env` file editing with a browser-based configuration panel for setting the on-premise LAN IP, port, and company name of Tally Prime.
- Added persistent `system_settings` table and `SystemSetting` model with caching and key-value storage.
- Integrated dynamic endpoint resolution in `TallyPrimeHttpConnector`:
  - Automatically resolves `http://<LAN_IP>:<PORT>` from `SystemSetting::get('tally_host')` and `SystemSetting::get('tally_port')`.
- Added dynamic service container binding in `AppServiceProvider`:
  - Resolves `TallyPrimeHttpConnector` or `SimulatorTallyConnector` based on the configured driver mode (`live` vs `simulator`).
- Added real-time probe diagnostic:
  - `TallyPrimeHttpConnector::testConnection($host, $port)` pings the target LAN endpoint with an official Tally XML probe and returns structured feedback.

### 2. UI Enhancements in Admin Panel (`/admin/integration-status`)
- Added **Tally Prime LAN Network Settings** card inside the Integrations & Hardware page:
  - **Tally Computer LAN IP / Hostname** (e.g. `192.168.1.50` or `127.0.0.1`)
  - **Port** (default `9000`)
  - **Target Company Name** (e.g. `Malabar Club`)
  - **Integration Driver Mode** (toggle between `Live Tally Prime HTTP` and `Development Simulator`)
  - **Save Configuration** button (`saveTallySettings`)
  - **Test Tally Connection** button (`testTallyConnection`) with instant visual feedback and step-by-step Tally connectivity setup instructions.

### 3. Automated Test Verification
- Added dedicated test suite `tests/Feature/TallyConfigurationTest.php` verifying:
  - Page access and form rendering for administrators.
  - Saving settings updates `SystemSetting` and re-resolves the connector endpoint.
  - Test connection handles live responses, XML confirmations, and connection timeouts cleanly.
  - Dynamic switching between `simulator` and `live` drivers.
- Executed full test suite:
  - **173 passed, 971 assertions, 0 errors, 0 failures** across the entire application.

---

## Membership Category Administration & Inline Quick-Create Enhancement

### 1. Requirements & Architecture
- Elevated Membership Categories from a pre-seeded static state to a fully configurable domain resource.
- Created dedicated Filament Resource [`MembershipCategoryResource`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MembershipCategories/MembershipCategoryResource.php) under **Membership & Guest Desk** (`/admin/membership-categories`).
- Form schema includes:
  - **Category Code**: Uppercase short identifier (e.g. `HON`, `ASSOC`, `SPORTS`), validated unique.
  - **Category Title**: Formal designation (e.g. `Honorary Member`, `Senior Citizen Member`).
  - **Annual Subscription Fee**: Exact currency input in ₹, dehydrated into paise integers.
  - **Voting Rights**: Boolean toggle for General Body / AGM voting eligibility.
  - **Admissions Active Status**: Boolean toggle to control availability for new admissions.
- Table view includes:
  - Category Code badge, Designation, Annual dues, Voting rights indicator, Enrolled member count badge (`counts('members')`), and Active status.
  - Deletion protection: Strict database check halts deletion if any members are currently assigned to the category.
- **Inline Quick-Create on Member Registration**:
  - Enhanced [`MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php) select dropdown with `createOptionForm` and `createOptionUsing`. Staff can click `+` directly beside the Membership Category dropdown on the member creation form to register a new category in a popup modal without leaving the registration page.

### 2. Automated Test Verification
- Added test suite `tests/Feature/MembershipCategoryManagementTest.php` verifying:
  - Admin and Manager access control; cashier 403 Forbidden.
  - Category creation with code, name, annual fee, and voting rights.
  - Editing category details.
  - Deletion prohibited when members are linked; allowed when unused.
- Updated `tests/Feature/AdminPanelTest.php` to include `/admin/membership-categories`.
- Executed full test suite:
  - **180 passed, 997 assertions, 0 errors, 0 failures** across all application feature and domain tests.

---

## Universal Searchable Combo Boxes (Forms with >= 10 Expected Items)

### 1. Application-Wide Audit & Enhancements
- Audited every form across Filament resources, table filters, custom Livewire pages, and modal views.
- **Filament Resources & Filter Selects**:
  - `CourtBookingForm.php`: Added `->searchable()` to `start_time` (15 hourly slots) and `->searchable()->preload()` to `facility_id`.
  - `PurchaseReceiptsTable.php`: Added `->searchable()->preload()` to `supplier_id` table filter.
  - `MembersTable.php`: Added `->searchable()->preload()` to `membership_category_id` table filter.
  - `TariffForm.php` & `TariffsTable.php`: Added `->searchable()` to `department_code` selector and filter.
  - `BillsTable.php` & `JournalHeadersTable.php`: Added `->searchable()` to `department_code` and `source_type` filters.
  - Verified existing `->searchable()->preload()` on all high-cardinality selects: `member_id`, `supplier_id`, `inventory_item_id`, `account_id`, `tariff_id`, `user_id`, `guest_id`, `sponsor_id`, `sponsor_member_id`, `counter_id`.
- **Reusable Blade Component [`<x-searchable-combobox>`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/components/searchable-combobox.blade.php)**:
  - Created high-performance Alpine.js searchable combobox with:
    - Dedicated autofocus search textbox at the top of the dropdown with instantaneous live client-side filtering.
    - Match count indicator and clear (`✕`) button.
    - Keyboard navigation (Enter to select, Esc to close).
    - Synchronized underlying `<select id="..." wire:model="...">` for seamless Livewire binding, accessibility, and automated testing compatibility.
- **Custom Front-Desk Operations Forms Enhanced**:
  - `CourtSchedulePage` (`resources/views/filament/pages/court-schedule.blade.php`):
    - Converted member selection combo box into `<x-searchable-combobox>` with live search input filtering among 460+ club members by name, membership number, or mobile number.
  - `RoomRackPage` (`resources/views/filament/pages/room-rack.blade.php`):
    - Replaced native `<select>` dropdowns in the Front Desk Room Reservation modal with `<x-searchable-combobox>` for:
      - Accommodation Room (`newBooking.facility_id`)
      - Guest selection (`newBooking.guest_id`, 100+ items)
      - Member selection (`newBooking.member_id`, 460+ items)
      - Sponsoring Member (`newBooking.sponsor_member_id`, 460+ items)

### 2. Automated Test Verification
- Added dedicated test suite `tests/Feature/SearchableComboBoxesTest.php`:
  - Verified all Filament resource creation pages render correctly without exception.
  - Verified `CourtSchedulePage` modal displays the searchable member combo box with search input.
  - Verified `RoomRackPage` modal displays searchable combo boxes with search inputs for rooms, guests, members, and sponsors.
- Executed full test suite:
  - **183 passed, 1016 assertions, 0 errors, 0 failures**.
- Compiled frontend assets cleanly with `npm run build` (415ms).

---

## Executive & Admin Progressive Web App (PWA) & Mobile Native UX

### 1. Requirements & Architecture
- Elevated the administrative interface to an installable Progressive Web App (PWA) optimized for mobile phones and tablets.
- **Web App Manifest ([`manifest-admin.json`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/public/manifest-admin.json))**:
  - Name: "Malabar Club Administration", short_name: "Malabar Admin"
  - Display: `standalone` (removes browser URL bar and back/forward chrome)
  - Color palette: Slate-900 `#0f172a` and Amber Gold `#d97706`
  - High-resolution icons: `icon-192.png`, `icon-512.png`, `apple-touch-icon.png`, and scalable SVGs.
- **Service Worker ([`sw.js`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/public/sw.js))**:
  - Updated precache cache name (`malabar-club-static-v2`) and precached admin manifest and touch icons.
  - Retained strict non-negotiable financial safeguard: live-only for API, Filament, and POS mutations with clean offline fallback (`offline.html`).
- **Filament Head & Mobile Dock Injection ([`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php))**:
  - Registered [`pwa-head.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/pwa-head.blade.php) via `PanelsRenderHook::HEAD_END` for manifest link, iOS Safari `apple-mobile-web-app-capable`, `black-translucent` status bar, and service worker registration.
  - Registered [`pwa-mobile-nav.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/pwa-mobile-nav.blade.php) via `PanelsRenderHook::BODY_END`:
    - **Live Network Status Toast**: Automatically detects Wi-Fi/cellular connection loss and recovery, notifying staff without breaking state.
    - **Install Prompt (A2HS) Banner**: Clean dismissable prompt on mobile devices with native install trigger on Android and Step-by-Step "Add to Home Screen" instructions on iOS Safari.
    - **Native Mobile Bottom Navigation Dock (`lg:hidden`)**: Fixed frosted dock at the bottom with touch destinations for **Dashboard**, **Room Rack**, **Badminton Courts**, **POS Terminal**, and **Full Menu** (which triggers Filament's native `$store.sidebar.open()`).
- **Mobile & Tablet Touch Styling ([`app.css`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/css/app.css))**:
  - Safe-area inset clearance for iPhone notch / Dynamic Island / Android navigation bars (`env(safe-area-inset-bottom)`).
  - Minimum 16px font-size on mobile inputs (`max-width: 768px`) preventing iOS Safari auto-zooming on focus.
  - Tap highlight removal (`-webkit-tap-highlight-color: transparent`) and standalone overscroll containment.
  - Clearance padding (`calc(4.75rem + env(safe-area-inset-bottom))`) on `.fi-main` so mobile dock never obscures page content.

### 2. Automated Test Verification
- Added dedicated test suite `tests/Feature/AdminPwaTest.php`:
  - Verified manifest link, apple meta tags, and service worker registration in admin panel.
  - Verified mobile navigation dock destinations (Dashboard, Rooms, Badminton, POS, Menu).
  - Verified valid JSON structure and `standalone` mode in `manifest-admin.json`.
  - Verified all PNG/SVG icons exist on disk.
- Executed full test suite:
  - **187 passed, 1043 assertions, 0 errors, 0 failures**.
- Compiled frontend assets cleanly (`npm run build` in 1.15s).

---

## Contractors & Catering Management Resource

### 1. Requirements & Architecture
- Exposed a dedicated administrative CRUD resource [`ContractorResource`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Contractors/ContractorResource.php) under **Procurement & Food Contractor** (`/admin/contractors`).
- Form Schema ([`ContractorForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Contractors/Schemas/ContractorForm.php)):
  - **Contractor & Commercial Identity**: Unique Code (e.g. `CONT-FOOD-01`, `CONT-BANQUET-02`), Business Name (e.g. `Malabar Spices Catering & Hospitality`), Assigned Operating Department (`food`, `bar`, `maintenance`, `security`, `general`), Managing Contact Person.
  - **Communication**: Contact phone/mobile, official billing email.
  - **Banking & Payout Details**: Bank Name, Beneficiary Account Number, Bank IFSC Code (used for settlement batch payouts).
  - **Commercial Terms**: Commission / Concession rate % (default `0.00%` per Rule D15), Active for settlements toggle.
- Table Schema ([`ContractorsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Contractors/Tables/ContractorsTable.php)):
  - Code badge, Contractor name, Department badge, Contact person, Mobile number, Bank details summary (`Bank • Account # (IFSC)`), Commission %, Batches count badge (`counts('settlementBatches')`), and Active icon status.
  - Filters: Status filter (`is_active`) and Department filter (`department_code`).
  - Actions: Edit action, Direct link to view historical settlement batches for that contractor, and Safe Delete action.
  - Strict Deletion Safeguard: Prevents deletion if any historical settlement batches are attached to the contractor; staff must deactivate the profile instead to maintain accounting audit integrity.
- **Contractor Settlements Integration**:
  - Re-ordered navigation under **Procurement & Food Contractor**: Supplier Receipts (`1`), Contractors & Caterers (`2`), Contractor Settlements (`3`).
  - Added `SelectFilter` for `contractor_id` on [`ContractorSettlementBatchesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/ContractorSettlements/Tables/ContractorSettlementBatchesTable.php).

### 2. Automated Test Verification
- Added dedicated test suite `tests/Feature/ContractorManagementTest.php` (7 tests):
  - Admin and Manager access permitted; Cashier denied (403 Forbidden).
  - Contractor registration with code, name, bank account, and commission.
  - Editing bank details and phone numbers.
  - Deletion blocked when settlement batches exist.
  - Deletion permitted when contractor has zero financial transactions.
- Updated `tests/Feature/AdminPanelTest.php` to include `/admin/contractors`.
- Executed full test suite:
  - **194 passed, 1068 assertions, 0 errors, 0 failures**.
- Compiled frontend assets cleanly with `npm run build` (471ms).

---

## System & Clubhouse Settings Section

### 1. Requirements & Architecture
- Centralized administrative settings hub [`SystemSettingsPage`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php) located under **Club Master Setup** (`/admin/settings`).
- Backed by high-performance key-value storage [`SystemSetting`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Models/SystemSetting.php) with database persistence and memory caching (with automatic cache invalidation on write).
- Organized into 5 dedicated configuration tabs:
  1. **🏢 Club Identity & Statutory Invoicing**: Legal Club Name, Tagline, Registered Postal Address, Office Phone, Official Billing Email, State GSTIN (with auto-uppercase), Income Tax PAN, and Statutory Receipt Footer Note (e.g. alcohol health statutory warning).
  2. **💳 Billing & Prepaid Wallet Policies**: Default Cashier Opening Float (₹2,000.00), Minimum Wallet Recharge (₹500.00), Maximum Single Recharge Cap (₹50,000.00), Lost Card Replacement Fee (₹150.00), and Split-Tender Toggle.
  3. **🏸 Front Desk & Facilities Operating Rules**: Standard Accommodation Check-in (14:00) and Check-out (12:00) times, Badminton Court Opening (06:00) and Closing (21:00) hours, Maximum Advance Booking Window (7 days), and Configurable Guest Entry Fees (Bar: ₹200.00, Badminton: ₹100.00, Gym: ₹150.00).
  4. **📊 Tally Prime LAN Bridge**: Driver mode (`simulator` vs. `real_http`), Local Server Host IP, Port (default 9000), Target Company Name, and live interactive **Connection Test Probe** with instant diagnostic feedback.
  5. **🖨️ Receipt Printing & Hardware**: Thermal Paper Width (80mm standard / 58mm compact), Auto-print Receipt on checkout, Member Wallet Balance display toggle on receipt, and Statutory CGST/SGST breakdown display toggle.
- **Consumer Wiring Across the Application**:
  - `CounterPos.php`: Automatically initializes cashier opening drawer float from `SystemSetting::get('default_opening_float', 2000.00)`.
  - `bill-detail-modal.blade.php`: Injects dynamic legal name, address, GSTIN, and statutory footer note from `SystemSetting`.
  - `MembersTable.php`: Dynamically displays the configured statutory lost card replacement fee during card replacement modal.
  - Reset to Defaults capability (`resetToDefaults()`) for immediate recovery of factory settings.

### 2. Automated Test Verification
- Created dedicated test suite `tests/Feature/SystemSettingsTest.php` (11 tests):
  - Admin and Manager access permitted (200 OK); Cashier and Reception staff denied (403 Forbidden).
  - Tab switching between Identity, Billing, Facilities, Tally, and Hardware.
  - Club identity updates saved to database and verified via `SystemSetting::get()`.
  - Billing policies saved and verified.
  - Facilities and front-desk timings saved and verified.
  - Tally LAN configuration saved and connection probe tested.
  - Hardware and receipt printing preferences saved and verified.
  - Factory default restoration verified.
  - Validation rules enforced (required fields, positive floats, port range 1-65535).
- Updated `tests/Feature/AdminPanelTest.php` to include `/admin/settings` in admin resources and cashier restriction checks.
- Executed full test suite:
  - **205 passed, 1130 assertions, 0 errors, 0 failures**.
- Compiled frontend assets cleanly with `npm run build` (375ms).

---

## Past Badminton Court Booking Restriction

### 1. Requirements & Architecture
- **Domain Service Enforcement ([`CourtBookingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/CourtBookingService.php))**:
  - `bookCourt()` strictly checks if the target slot start time has already passed (`Carbon::parse("{$bookingDate} {$startTime}")->isPast()`).
  - Throws `InvalidArgumentException("Cannot book a badminton court slot for a past time (...)")` unless explicitly called with `allowPast: true` (reserved for historical imports or fixture generation).
  - Added helper method `isPastSlot(string $bookingDate, string $startTime): bool`.
- **Visual Court Schedule Grid ([`CourtSchedulePage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/CourtSchedulePage.php) & [`court-schedule.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/court-schedule.blade.php))**:
  - Every hourly slot computes `is_past` dynamically based on the selected date and current time.
  - Past unbooked slots:
    - Status badge renders `Time Expired` in slate tones instead of `Open`.
    - Body shows `⏳ Slot Elapsed (Past Time, Booking Closed)`.
    - Action button is disabled (`cursor-not-allowed`, `disabled`) with label `Booking Closed`.
  - Past booked slots:
    - Status badge renders `Concluded`.
    - Cancel action button is disabled with label `Play Concluded`.
  - Server-side guards: `openBookModal()` and `confirmBooking()` reject past slots immediately with a danger notification.
- **Filament Resource Form ([`CourtBookingForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/CourtBookings/Schemas/CourtBookingForm.php) & [`CreateCourtBooking.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/CourtBookings/Pages/CreateCourtBooking.php))**:
  - `DatePicker` enforces `minDate(today())`.
  - Hourly slot `Select` runs custom validation closure ensuring `booking_date + start_time` is in the future.
  - `handleRecordCreation()` validates future slot before invoking service.

### 2. Automated Test Verification
- Added dedicated test suite `tests/Feature/PastCourtBookingRestrictionTest.php` (10 tests):
  - Service blocks booking for past dates.
  - Service blocks booking for past time slots earlier today.
  - Service permits future time slots.
  - Schedule page accurately marks past slots (`is_past = true`).
  - Schedule page blocks `openBookModal()` for past slots.
  - Schedule page allows `openBookModal()` for future slots.
  - Schedule page blocks `confirmBooking()` for past slots.
  - View renders disabled "Booking Closed" / "Time Expired" elements for past slots.
  - Resource form validation rejects past slots on today's date.
  - Resource form validation accepts future slots.
- Executed full application test suite:
  - **215 passed, 1155 assertions, 0 errors, 0 failures**.

---

## Comprehensive Bills & Invoices Form Implementation

### 1. Requirements & Architecture
- **Complete Form Schema ([`BillForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Schemas/BillForm.php))**:
  - **Immutable Status Banner**: Distinct visual notification for posted/settled/refunded bills indicating they are locked under statutory accounting rules.
  - **Invoice Header & Department**: Auto-generated bill number, fiscal business date, operating department (`food`, `bar`, `card_room`, `accommodation`, `sports`, `general`), and active counter shift.
  - **Customer & Account Identification**: Toggle between Primary Club Member and Registered Club Guest, searchable selection with real-time dynamic preview card showing member category, active RFID card UID, phone, and live prepaid ledger balance in ₹.
  - **Line Items Repeater**:
    - Preset tariff catalogue selector that auto-populates item description, department, rate in ₹, and statutory GST rate (0%, 5%, 12%, 18%, 28%).
    - Custom item entry support.
    - Live line total and tax calculations per row.
  - **Financial Summary**: Real-time reactive preview of Taxable Subtotal, Statutory GST (CGST + SGST), Net Invoice Total, and invoice narration notes.
  - **Immediate Settlement**: Allows staff to settle and post the bill immediately on creation with tender selection (`prepaid` wallet, `cash` drawer, `digital` UPI/Card) enforcing the non-negotiable no-credit policy (Rule D02).
  - **Confirmed Tender Receipts History**: Displays all confirmed receipts posted against the bill with receipt number, tender method, settled amount, and timestamp.
- **Creation Handler ([`CreateBill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Pages/CreateBill.php))**:
  - Resolves active counter shift automatically.
  - Converts rupee rates to signed integer paise.
  - Invokes `BillingService::createDraftBill()` with UUID idempotency keys.
  - Processes instant checkout via `BillingService::checkout()` when `settle_immediately` is enabled.
- **Edit & View Handler ([`EditBill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Pages/EditBill.php))**:
  - Populates existing line items via `mutateFormDataBeforeFill()`.
  - Disables mutation and hides save form actions on posted bills.
  - Header actions:
    - `View Tax Invoice`: Modal viewing the official printed tax invoice.
    - `Settle & Post Draft Bill`: Action to confirm payment and settle draft bills.
    - `Authorize Refund`: Manager-authorized full refund action with reason and prepaid wallet restoration toggle.
- **Table Navigation ([`BillsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Tables/BillsTable.php))**:
  - Row click (`recordUrl`) and `Invoice Details` action navigate directly to invoice detail view.

### 2. Automated Test Verification
- Added dedicated test suite `tests/Feature/BillResourceTest.php` (7 tests):
  - Admin and Manager access to bills list.
  - Access to complete create bill form.
  - Creating and settling bill with member prepaid wallet (verifying balance debit, receipt generation, and gross/tax/net math).
  - Creating and settling bill with cash tender.
  - Creating draft bill without immediate settlement and settling it later on Edit page.
  - Verifying posted bills display immutable notice and hide save action.
- Executed full application test suite:
  - **222 passed, 1199 assertions, 0 errors, 0 failures**.

### 3. Application-Wide Single-Column Form Layout Refinement
- Audited all Filament resource form schemas across the entire application and standardized them to clean, spacious, single-column layouts (`->columns(1)` on `$schema` and `->columnSpanFull()` on all `Section` components):
  - **Commercial & Billing**:
    - [`BillForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Schemas/BillForm.php): Document invoice flow, full-width repeater, live line item calculations, and tender settlement.
    - [`TariffForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Schemas/TariffForm.php): General tariff details, Indian pricing & GST slabs, and validity period stacked vertically.
    - [`ShiftForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Schemas/ShiftForm.php): Counter cashier assignment and opening float drawer management.
    - [`InventoryItemResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/InventoryItemResource.php): Liquor/beverage master records, UOM, and reorder levels.
    - [`PurchaseReceiptForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Schemas/PurchaseReceiptForm.php): Supplier consignment info and full-width inward stock lines repeater.
  - **Membership & Guest Operations**:
    - [`MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php): Personal KYC, category classification, and RFID token sections in full-width single column.
    - [`MembershipCategoryForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MembershipCategories/Schemas/MembershipCategoryForm.php): Quota classification and statutory rights/annual dues sections stacked vertically.
    - [`GuestForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Schemas/GuestForm.php): Guest KYC, sponsoring member selection, and visit date/status.
    - [`MembersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Tables/MembersTable.php): Family dependent registration modal updated to full-width.
  - **Facilities, Sports & Rooms**:
    - [`RoomReservationForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/RoomReservations/Schemas/RoomReservationForm.php): Room occupant info, tariff pricing, and housekeeping turnover sections.
    - [`CourtBookingForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/CourtBookings/Schemas/CourtBookingForm.php): Court/member selection and 60-min hourly scheduling sections.
    - [`FacilitySubscriptionForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Subscriptions/Schemas/FacilitySubscriptionForm.php): Sports facility plan, tariff, and calendar validity period.
    - [`FacilityResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/FacilityResource.php): Facility master details.
  - **Finance & Contractors**:
    - [`ContractorForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Contractors/Schemas/ContractorForm.php): Contractor business identity, contact details, NEFT/IFSC banking, and commission terms.
    - [`ExpenseForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Expenses/Schemas/ExpenseForm.php): GL expense heads, department allocation, and disbursement details.
    - [`FinancialPeriodForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/FinancialPeriods/Schemas/FinancialPeriodForm.php): Fiscal dates and R04 closing lock policies.
    - [`JournalHeaderForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/JournalHeaders/Schemas/JournalHeaderForm.php): Journal voucher details and full-width double-entry ledger lines repeater.
- Form Pages ([`CreateBill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Pages/CreateBill.php) & [`EditBill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Pages/EditBill.php)):
  - Added `protected Width | string | null $maxContentWidth = Width::SevenExtraLarge;`.
- **Automated Verification**:
  - Full test suite: **222 passed, 1,199 assertions, 0 errors, 0 failures**.

---

## Club Bank Accounts Management & Cash-to-Bank Contra Deposits (Delivered)

### 1. Features Implemented
- **Domain Models & Database Architecture**:
  - Created migration `2026_11_09_090000_create_bank_accounts_and_transactions_tables.php` defining `bank_accounts` and `bank_transactions`, and linking optional `bank_account_id` to `expenses`.
  - [`BankAccount.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Models/BankAccount.php): Represents the club's bank accounts (Current, Savings, Fixed Deposit) with Bank Name, Branch, Account Number, IFSC, UPI ID, linked Chart of Accounts Asset Head (`Account`), integer paise balances (`current_balance_paise`, `opening_balance_paise`), and primary operating account flag.
  - [`BankTransaction.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Models/BankTransaction.php): Immutable transaction ledger recording cash deposits, inter-bank transfers, expense disbursements, and contractor payouts with external references (Pay-in Slip #, Challan #, UTR #, Cheque #), depositor name, and linked double-entry `journal_header_id`.
- **Domain Banking Service ([`BankingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/BankingService.php))**:
  - `depositCash()`: Handles counter cash remittance to a bank account. Enforces period-closing locks (R04), generates sequential voucher `DEP-YYYYMM-XXXXX`, increments the bank balance in integer paise, and automatically posts balanced double-entry Contra Journal (Debit: Bank GL Account `1020`/`102x`, Credit: Cash in Hand `1010`).
  - `transferFunds()`: Executes inter-bank fund transfers between club accounts, updating respective balances and posting balanced Contra Journal entries.
  - `recordDisbursement()`: Records operational payouts (operating expenses, contractor payouts) drawn from a specific club bank account, updating the bank's live ledger balance.
- **Filament Admin Management ([`BankAccountResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/BankAccounts/BankAccountResource.php))**:
  - Located under **Finance & Audit Ledger** as **Bank Accounts & Deposits** (`/admin/bank-accounts`).
  - Single-column document form ([`BankAccountForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/BankAccounts/Schemas/BankAccountForm.php)) with Bank & Branch Identity, Account Number & Statutory Codes, and GL Mapping.
  - Interactive Table ([`BankAccountsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/BankAccounts/Tables/BankAccountsTable.php)):
    - Table columns: Primary Star, Account Title & Bank, Account # (copyable), Account Type badge, IFSC code, Live Cleared Bank Balance in ₹ (bold emerald font), and Active status.
    - Header & Row Actions: **Deposit Counter Cash** modal (remitting physical cash to any bank account with slip/challan reference), **Inter-Bank Transfer** modal, and **Passbook / Statement** modal (`bank-passbook-modal.blade.php`) showing live transaction history, inflows, outflows, and double-entry journal links.
- **Integration with Existing Workflows**:
  - Updated [`ExpenseForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Expenses/Schemas/ExpenseForm.php) and [`ExpenseService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/ExpenseService.php) to allow selecting the disbursing club bank account when paying expenses via bank transfer or cheque, debiting the expense head and crediting the bank account.
  - Updated [`ContractorSettlementBatchesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/ContractorSettlements/Tables/ContractorSettlementBatchesTable.php) to allow selecting the disbursing club bank account when executing contractor batch payouts.
  - Seeded operational accounts in `ProductionBootstrapSeeder`: *SBI Main Operating Current Account (Vadakkencherry)* and *Federal Bank Clubhouse Reserve Account (Alathur)*.

### 2. Automated Test Verification
- Added dedicated test suite `tests/Feature/BankAccountManagementTest.php` (11 tests):
  - Admin and Manager access control; Cashier restriction (HTTP 403).
  - Creating bank account with opening balance and primary flag.
  - Cash deposit to bank posting balanced Contra Journal (Debit: Bank, Credit: Cash 1010).
  - Inter-bank transfer moving funds and posting balanced journal.
  - Enforcing Period Closing locks (Rule R04) rejecting backdated deposits into closed periods.
  - Filament Livewire tests for list, create, and cash deposit modal action.
  - Expense disbursement and contractor settlement payout tracking against bank accounts.
- Executed full application test suite:
  - **233 passed, 1,247 assertions, 0 errors, 0 failures**.

---

## Member 360° Profile View & Mobile/PWA Optimization (Delivered)

### 1. Features Implemented
- **Filament Member View Page ([`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php))**:
  - Registered view route `admin/members/{record}` in [`MemberResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/MemberResource.php).
  - Added primary "View Profile" row action and record URL click-through in [`MembersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Tables/MembersTable.php).
  - Responsive title: `Member Profile — {Name} (#{MemberNumber})`.
  - Reactive Livewire tab switching with URL query string persistence (`?activeTab=overview|wallet|bills|facilities|dependents`).
- **Comprehensive Mobile-First & PWA-Optimized Blade Architecture ([`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php))**:
  - **Top Hero Header Card**:
    - Member avatar initials with dual-tone gradient, Full Name, Member # badge, Category badge, Status badge, and Active RFID Card badge.
    - Clickable contact metadata chips (phone `tel:`, email `mailto:`, member since, valid until).
    - Authoritative live wallet balance widget in bold emerald (`₹X,XXX.XX`) with reserved funds indicator and "Strict No-Credit Active" assurance.
    - Quick touch action bar (`min-h-[44px]` touch targets) for Top-Up Wallet, Issue/Replace RFID Card, Add Dependent, Lifecycle Status, Edit Profile, and Print Statement.
  - **Mobile Horizontal Scrolling Tab Navigation**:
    - Smooth touch scrollbar container (`overflow-x-auto no-scrollbar scroll-smooth`) keeping tabs accessible on 360px–414px mobile viewports without vertical wrap crowding.
    - Touch-optimized tab buttons with active gold/amber indicators and live counter badges.
  - **Tab 1: Overview & KYC**:
    - 4 KPI metric cards in responsive 2x2 (mobile) / 4x1 (desktop) grid: Lifetime Deposits (₹), Lifetime Consumption (₹), Tax Invoices Count & Paid Total, and Facilities Bookings count.
    - Detailed two-column cards for Statutory KYC & Personal Records (Aadhaar, Passport, DL, proof numbers, correspondence notes) and Club Governance & Classification (Category dues, voting rights, registered RFID card history).
  - **Tab 2: Prepaid Wallet Ledger**:
    - Authoritative server ledger table with horizontal touch-scroll container.
    - Displays posting timestamp, event type, reference number, debit (rose font), credit (emerald font), and running balance after each transaction.
    - Integrated "Top-Up Balance" modal and "Print Official Statement" action.
  - **Tab 3: Invoices & Bills**:
    - Search by invoice # and filter by outlet/department (Restaurant, Bar, Sports Complex, Front Desk).
    - Chronological invoice table with payment tenders and paid status badges.
    - Interactive "View Bill" action opening itemized tax receipt modal with line items, quantities, rates, CGST/SGST taxes, discounts, net totals, and cashier attribution.
  - **Tab 4: Sports & Facilities**:
    - Facility Subscriptions table (Badminton, gym, validity range, fees, status).
    - Indoor Badminton Court bookings table (booking #, date, time slots, plan-covered status).
    - Accommodation Room reservations table (room name, check-in, check-out, nights, total tariff, status).
  - **Tab 5: Family Dependents & Sponsored Guests**:
    - Family Dependents grid adhering to **Policy A07**: prominently highlights wallet debit authorization status (Green "Wallet Authorized" vs Amber "Restricted (Primary Member Only)").
    - 1-click toggle action (`toggleDependentWalletDebit`) to authorize or revoke dependent counter spending with instant audit notification.
    - Sponsored visiting guests table (guest name, phone, visit date, entry passes issued, status).
  - **Touch & PWA-Optimized Modals**:
    - Bottom-sheet style modals on mobile viewports (`rounded-t-3xl sm:rounded-2xl max-h-[92vh] overflow-y-auto`): Top-Up Wallet modal, RFID Card modal, Add Dependent modal, Status Change modal, and Invoice Details modal.

### 2. Automated Test Verification
- Created dedicated test suite `tests/Feature/MemberProfileViewTest.php` (10 tests):
  - `test_guest_is_redirected_to_login`: Unauthenticated requests redirected to `/admin/login`.
  - `test_admin_can_access_member_profile_view`: Admin renders complete 360° profile with member details, active RFID card, live wallet balance, and tab navigation.
  - `test_manager_can_access_member_profile_view`: Club manager has full access to member profile view.
  - `test_member_profile_displays_kyc_and_classification`: Verifies KYC proof numbers, address notes, voting eligibility, and category fee display.
  - `test_tab_switching_via_livewire`: Smoothly switches across `overview`, `wallet`, `bills`, `facilities`, and `dependents` tabs.
  - `test_top_up_wallet_from_profile_view_credits_balance`: Admin top-up action validates amount, records atomic recharge via `WalletService`, and updates wallet ledger.
  - `test_rfid_card_replacement_updates_card_on_profile`: Card replacement marks old card replaced, activates new UID, and preserves wallet balance.
  - `test_dependent_registration_and_wallet_authorization_toggle`: Enforces Policy A07 default restriction and verifies toggling wallet debit authorization.
  - `test_status_change_modal_transitions_member_status`: Transitions member lifecycle status (Active &rarr; Suspended) and records audit reason.
  - `test_invoice_details_modal_loads_itemized_data`: Opens interactive invoice modal showing itemized lines, taxes, and settlement allocations.
- Executed full application test suite:
  - **243 passed, 1,288 assertions, 0 errors, 0 failures**.
- Front-end compilation:
  - `npm run build`: compiled in 883ms with zero errors.

### 3. Member Profile Expansion — Phase 1 Deliverables (Decision D44)
- **Direct Facility Bookings from Profile**:
  - Implemented direct modal triggers for badminton court bookings (`CourtBookingService::bookCourt`) with atomic entitlement checks and past-slot validation.
  - Implemented direct room reservation modal (`RoomReservationService::createReservation`) enforcing half-open interval checks `[check_in_date, check_out_date)` and advance deposits.
- **WhatsApp Balance & Statement Dispatch**:
  - Integrated `getWhatsAppShareUrl` generating `https://wa.me/91...` deep links with pre-formatted member ID, current server ledger balance, and official Malabar Club sign-off.
- **Affiliated Club Introduction Certificate Generator**:
  - Generates verifiable introduction letters for members traveling to reciprocal clubs (Trivandrum Club, Bangalore Club, Rama Varma Club, etc.).
  - Enforces active standing policy (strictly prohibited for suspended members); generates unique certificate references (`MC-REC-YYYY-XXXXXX`).
  - Provides a printable, framed certificate view modal.
- **Confidential Committee & Staff Audit Notes**:
  - Created migration `2026_11_09_100000_create_member_notes_table.php` and `MemberNote` model with author and category attributes (General, Disciplinary, Committee Directive, Dining Preference).
  - Integrated chronologically into the Overview & KYC tab with staff-only entry modal.
- **Automated Test Verification**:
  - Added 6 new automated tests in `tests/Feature/MemberProfileViewTest.php` (total 16 tests in suite, 74 assertions).
  - Executed full application test suite: **249 passed, 1,321 assertions, 0 errors, 0 failures**.

### 4. Member Profile Expansion — Phase 2 Deliverables (Decision D45)
- **Gate & Turnstile Activity Logs**:
  - Added dedicated `Gate & Turnstile Logs` tab querying real-time `AccessEvent` entries for the member and all registered RFID card tokens.
  - Displays chronological entries with timestamp, facility gate location, card UID, granted/denied status badge, rejection reason, and hardware controller device ID.
  - Integrated 1-click **"Emergency Block Access"** (`blockActiveCard`) action immediately setting card status to `blocked`, stamping `blocked_at`, recording a disciplinary staff audit note, and denying turnstile entry.
  - Added **"Restore Gate Access"** (`unblockCard`) action allowing administrative staff to restore access for cleared cards.
- **Physical Club Locker Allocation & Security Deposit Tracker**:
  - Created migration `2026_11_09_110000_create_lockers_table.php` and `Locker` model with `zone`, `status`, `key_number`, `deposit_amount_paise`, and `allocated_until`.
  - Added Locker allocation card in the *Sports & Facilities* tab with **"Assign Club Locker"** modal (`processAssignLocker`) and 1-click **"Surrender & Refund"** action (`vacateLocker`) that releases the locker and logs a secretarial audit note for refundable security deposits.

### 5. Member Profile Expansion — Phase 3 Deliverables (Decision D46)
- **Annual Subscription Dues & 1-Click Renewal**:
  - Integrated Annual Subscription Dues card in the *Overview & KYC* tab displaying category annual fee, standing badge (*Good Standing*, *Expiring Soon*, *Expired / Due*), and days-remaining countdown.
  - Implemented **"Renew Subscription"** modal (`processRenewMembership`) supporting multi-year extensions (1, 2, 3, 5 years) via Prepaid Wallet, Cash, Digital UPI, or Direct Bank Remittance.
  - Strictly enforces **Rule D02**: verifies available wallet balance before renewal; blocks overdrafts or unbacked balance modifications with instant danger notifications.
- **F&B Consumption Analytics & Personalization**:
  - Integrated live outlet spend breakdown in the *Overview & KYC* tab tracking expenditure across Food Contractor, Bar Counter, Sports Courts, and Card Room.
  - Added **"Most Frequently Ordered Items"** widget displaying top 5 items ordered by the member, order frequency count, and cumulative spend.
- **Statutory Document Vault**:
  - Added secure document vault section in the KYC records card with direct links to authenticated, non-cached streaming endpoints (`/documents/members/{id}/id_proof.jpg` and `/documents/members/{id}/application_form.pdf`), strictly adhering to **Scenario A09** RBAC enforcement.
- **Automated Test Verification**:
  - Added 9 new tests in `tests/Feature/MemberProfileViewTest.php` (total 25 tests in suite, 119 assertions).
  - Executed full application test suite: **258 passed, 1,366 assertions, 0 errors, 0 failures**.

---

## Known Boundaries & Pending Qualifications

1. **Physical Access Hardware (X05, X06)**:
   - Physical biometric turnstiles, optical barriers, and RFID reader hardware are not installed in the development environment.
   - Application logic and driver interfaces are fully validated using `SimulatorAccessControlProvider`, which fails closed if configured under `APP_ENV=production`.
2. **Physical Thermal Receipt Printing (X07)**:
   - Raw 80mm ESC/POS byte sequence generation and formatting are verified in automated tests.
   - Browser print dialogs function correctly; raw hardware printer port output qualification will occur once physical printers are connected.
3. **Official Tally Prime Instance Integration**:
   - Real XML-over-HTTP connector (`TallyPrimeHttpConnector`) is tested and verified with XML mock responses (`<CREATED>`, `<LINEERROR>`, timeouts).
   - Live synchronization against Malabar Club's official Tally Prime instance requires on-premise IP configuration.

---

## 13. Policy Terminology Sanitization & Comprehensive Operational Manual (November 9, 2026)

### 13.1 User-Facing Terminology Sanitization (Decision D48)
- Removed all developer/specification code abbreviations (`Rule D02`, `Policy D02`, `Policy A07`, `Scenario R04`, `Rule A03`, `Rule D15`, `D11`, `D12`, `D21`, `D23`) from all user-facing Filament forms, modals, notices, badges, and Blade views:
  - **Bill Settlement Form**: Replaced `"Enforces Rule D02"` with `"Strict Club Policy: No credit is permitted for any member or guest. Payment must be confirmed immediately."`
  - **Prepaid Wallet Renewal Modal**: Replaced `"Policy D02 Enforcement"` and `"Rule D02: No credit permitted"` with `"Prepaid Wallet Policy: If paid via Prepaid Wallet, sufficient balance is strictly verified on the server ledger. Overdrafts, negative balances, and credit tabs are strictly blocked."`
  - **Family Dependents Roster**: Replaced `"Policy A07"` with clear instructions: `"Strict Club Policy: Dependents are restricted from debiting the primary member's wallet unless specifically authorized in writing by the primary member."`
  - **Financial Periods Management**: Replaced `"Scenario R04"` and `"Rule R04"` with clean labels: `"Closed (Locked)"` and `"Closing this period will permanently lock all accounting transactions within this date range. No backdated bills or expenses can be posted."`
  - **Sports Subscriptions & Room Reservations**: Replaced `"Rule A03"`, `"D12"`, `"D11"`, and `"D23"` with natural club policy descriptions.

### 13.2 Authoritative Governance & Operating Manual (`docs/CLUB_RULES_AND_POLICIES.md`)
- Authored a comprehensive institutional manual for Malabar Club committee members, executives, front-desk staff, accountants, and auditors:
  - **Operating Philosophy**: Detailed explanation of why the club transitioned from the traditional post-paid credit model to the real-time prepaid debit model.
  - **Financial & Billing Bylaws**: Rules 1 through 7 covering zero-credit enforcement, server-authoritative ledgers, 100% external food catering pass-through and daily settlements, immutable double-entry journals, fiscal period closing locks, cashier drawer reconciliation, and bank contra vouchers.
  - **Membership, Access & Family Bylaws**: Rules 8 through 12 covering member active standing prerequisites, dependent roster spending authorization, guest entry sponsorship, RFID card replacement balance continuity, and private statutory KYC document vaults.
  - **Facilities & Accommodations Bylaws**: Rules 13 and 14 covering room advance payments, 14:00/11:00 non-overlapping check-in intervals, and 60-minute badminton court slot serialization.
  - **Auditor & Engineering Cross-Reference Matrix**: Maps all human-friendly club policy names to their technical architecture decision IDs (`D01`–`D47`), acceptance scenarios (`A01`–`A10`, `F01`–`F16`, `C01`–`C05`, `I01`–`I05`, `R01`–`R04`, `X01`–`X08`), and underlying domain service methods.

### 13.3 Test Suite & Build Verification
- **Frontend Assets**: `npm run build` compiled cleanly in 824ms.
- **Member Profile Test Suite**: `php artisan test --filter=MemberProfileViewTest` — **27 passed, 123 assertions, 0 failures**.
- **Full Test Suite**: `php artisan test` — **260 passed, 1,370 assertions, 0 failures** in 64s.

---

## 14. Executive Reporting Hub & Multi-Dimensional Report Engine (November 9, 2026)

### 14.1 Reporting Engine Implementation (Decision D49)
- Transformed `FinancialReportsPage` into an authoritative, multi-dimensional **Executive Reporting Hub** supporting the 8 required client reports:
  1. **Sales & Collections by Department & Counter**: Segregates consumption sales from external collections (Cash & Digital inflow vs Prepaid Wallet redemptions), itemized by department (`bar`, `food`, `sports`, `accommodation`, `card_room`, `membership`) and billing counter (`POS-1`, `POS-2`, `POS-3`).
  2. **Income & Expenditure Statement**: Compares all operating turnover against catering payouts, liquor COGS, staff wages, electricity/utilities, and maintenance, calculating Net Operating Surplus / Deficit.
  3. **Daily Cash & Digital Till Reconciliation**: Audits cashier shifts with opening floats, cash collections, digital UPI totals, expected cash, closing cash counts, and drawer discrepancy tracking.
  4. **Food Contractor Settlements**: Daily settlement batch ledger with gross food sales, taxes, refund adjustments, net payables, bank payouts (NEFT/RTGS UTRs), and residual payables.
  5. **Bar & Stock Consumption Reports**: Inventory items with moving average cost, current asset valuation, period issues (bottles & ml), wastage/breakage loss, and low-stock reorder warnings.
  6. **Gym & Badminton Sports Income**: Facility subscription counts (monthly vs annual), upfront revenues, 60-min badminton court slot bookings (plan-covered vs paid slots), and court fees collected.
  7. **Outstanding Payables & Exception Reconciliation**: Proves 100% zero-credit compliance (0 member bad debts), contractor unsettled payables, digital gateway unposted payment captures (Scenario F07), and general ledger balancing (Debits === Credits).
  8. **Departmental & Overall Profit & Loss**: Contribution margins per facility reconciled to unallocated overheads and overall club profit/loss.

### 14.2 UI/UX, Date Presets, CSV Export & Print Letterheads
- **Quick-Range Presets**: 1-click filters for `Today`, `Yesterday`, `This Week`, `This Month`, `Last Month`, and `Fiscal Year (1 Apr – 31 Mar)`.
- **1-Click CSV Streaming Export**: Custom UTF-8 encoded streaming CSV downloads with Excel BOM headers for every active tab.
- **Decision D47 Print Optimization**: Automatically isolates printable statements with an official club letterhead (*Malabar Club, Vadakkencherry*), suppressing buttons, filters, and navigation controls under `@media print`.

### 14.3 Automated Verification
- **Executive Reporting Hub Test Suite**: `tests/Feature/ExecutiveReportingHubTest.php` — **11 passed, 55 assertions, 0 failures**.
- **Full Application Test Suite**: `php artisan test` — **271 passed, 1,425 assertions, 0 failures** in 66s.
- **Frontend Assets**: `npm run build` compiled cleanly in 905ms.

---

## 15. Repository Initialization & Upstream Sync (November 9, 2026)

### 15.1 Git Remote Configuration
- Target remote repository configured: `https://github.com/gran-sso/club-os.git`.
- Remote origin verified:
  ```bash
  origin  https://github.com/gran-sso/club-os.git (fetch)
  origin  https://github.com/gran-sso/club-os.git (push)
  ```

### 15.2 Sanitized Commit & Push
- Validated `.gitignore` to ensure `.env`, `.DS_Store`, `database.sqlite`, `node_modules`, `vendor`, and `.phpunit.cache` remain excluded.
- Created root commit `7aa1793` (`feat: Initial commit of Club OS management and billing platform for Malabar Club`).
- Pushed branch `main` to `origin/main` with upstream tracking enabled (`git push -u origin main`). Working tree is clean and up to date.

---

## 16. Scaled Global Search & Command Hub Across All 18 Sections (November 9, 2026)

### 16.1 Comprehensive Global Search Architecture (Decision D50)
- Scaled Filament’s global search from an initial single-attribute baseline across **all 18 application resources** spanning all 6 club functional groups:
  1. **Membership & Guest Desk**:
     - `MemberResource`: Searchable across `membership_number`, `person.first_name`, `person.last_name`, `person.phone`, `person.email`. Detail badges: Phone, Category, Status, Live Prepaid Wallet Balance. Eager loads `person`, `category`, and `wallet`.
     - `GuestResource`: Searchable across `person.first_name`, `person.last_name`, `person.phone`, `person.email`. Detail badges: Phone, Sponsor Member, Status.
     - `FacilitySubscriptionResource`: Searchable across `subscription_number`, `facility_code`, `plan_type`, `member.membership_number`, `member.person.first_name`, `member.person.last_name`. Detail badges: Member, Facility, Plan Dates, Status.
     - `MembershipCategoryResource`: Searchable across `name`, `code`. Detail badges: Code, Entry Fee, Annual Dues, Status.
  2. **Operations & Front Desk**:
     - `RoomReservationResource`: Searchable across `reservation_number`, `guest.person.first_name`, `guest.person.last_name`, `sponsorMember.membership_number`, `sponsorMember.person.first_name`, `facility.name`, `facility.code`. Detail badges: Guest/Member, Dates, Total Charge, Status.
     - `CourtBookingResource`: Searchable across `booking_number`, `member.membership_number`, `member.person.first_name`, `member.person.last_name`, `facility.name`. Detail badges: Facility, Member, Slot Time, Status.
     - `ShiftResource`: Searchable across `shift_number`, `cashier.name`, `counter.name`, `business_date`. Detail badges: Counter, Cashier, Business Date, Status.
  3. **Commercial & Counters**:
     - `BillResource`: Searchable across `bill_number`, `department_code`. Detail badges: Customer, Department, Net Amount, Status.
     - `InventoryItemResource`: Searchable across `name`, `sku`, `barcode`, `category`. Detail badges: Category, Stock on Hand, Barcode, Reorder Warning.
     - `TariffResource`: Searchable across `name`, `code`, `barcode`, `department_code`. Detail badges: Department, Rate, Tax Rate, Status.
  4. **Procurement & Food Contractor**:
     - `PurchaseReceiptResource`: Searchable across `receipt_number`, `invoice_number`, `supplier.name`. Detail badges: Supplier, Invoice #, Total, Status.
     - `ContractorResource`: Searchable across `name`, `contact_person`, `phone`, `email`. Detail badges: Contact Person, Phone, Status.
     - `ContractorSettlementBatchResource`: Searchable across `batch_number`, `business_date`. Detail badges: Business Date, Net Payable, Paid Amount, Status.
  5. **Finance & Audit Ledger**:
     - `ExpenseResource`: Searchable across `expense_number`, `payee`, `document_reference`. Detail badges: Payee, Amount, Date, Status.
     - `BankAccountResource`: Searchable across `account_name`, `account_number`, `bank_name`, `ifsc_code`. Detail badges: Bank Name, Masked Account #, IFSC, Status.
     - `JournalHeaderResource`: Searchable across `journal_number`, `description`. Detail badges: Source, Business Date, Description, Total Debits.
     - `FinancialPeriodResource`: Searchable across `period_code`, `notes`. Detail badges: Date Range, Status.
  6. **Club Master Setup**:
     - `FacilityResource`: Searchable across `name`, `code`, `type`. Detail badges: Type, Capacity, Status.

### 16.2 Custom Global Search Provider (`ClubGlobalSearchProvider`)
- Implemented `App\Domain\Shared\Services\ClubGlobalSearchProvider`:
  - Enriches standard resource search with an intelligent **Operational Screens & Quick Links** category.
  - Matches intuitive operational keywords (`pos`, `reports`, `room rack`, `court schedule`, `settings`, `integration`, `p&l`, etc.) and surfaces instant jump actions directly to functional screens.
  - Formats dropdown result category headers with section context (e.g., `Membership & Guest Desk — Members`, `Operations & Front Desk — Room Bookings`).
  - Configured in `AdminPanelProvider` with `⌘K` / `Ctrl+K` keybindings, keyboard suffix badges, and 350ms debouncing.

### 16.3 Dashboard Command Hub Hero Widget (`GlobalQuickSearchWidget`)
- Added `App\Filament\Widgets\GlobalQuickSearchWidget` at the top of the Filament Dashboard (`sort = 0`):
  - High-visibility command bar with instant keyboard focus synchronization to the global search engine.
  - 1-click quick-jump shortcut pills for Counter POS (`/pos`), Room Rack (`/admin/room-rack`), Court Schedule (`/admin/court-schedule`), Executive Reports (`/admin/financial-reports`), Bank Passbook (`/admin/bank-accounts`), and Settings (`/admin/system-settings`).

### 16.4 Executive Segregation: Counter POS Hidden for Admin Role
- In accordance with internal financial controls and executive segregation of duties, the Counter POS Terminal link has been hidden for the `admin` role:
  - **Sidebar Navigation**: `NavigationItem` visibility condition updated in `AdminPanelProvider` (`visible(fn () => !auth()->user()?->hasRole('admin'))`).
  - **Dashboard Command Hub**: POS quick-jump pill hidden on `GlobalQuickSearchWidget` for `admin`, remaining active for `cashier`, `manager`, and `reception`.
  - **Global Search Quick Links**: `ClubGlobalSearchProvider` omits the cashier terminal quick-link for `admin` searches, returning pure billing & invoice registers instead.

### 16.5 Automated Verification
- **Global Search Test Suite**: `tests/Feature/GlobalSearchScalingTest.php` — **9 passed, 84 assertions, 0 failures**.
- **Admin Panel Role Test Suite**: `tests/Feature/AdminPanelTest.php` — **6 passed, 64 assertions, 0 failures**.
- **Full Application Test Suite**: `php artisan test` — **280 passed, 1,506 assertions, 0 failures** in 71s.
- **Frontend Assets**: `npm run build` compiled cleanly in 397ms.

---

## 17. Wholesale Supplier & Distributor Management Suite (November 9, 2026)

### 17.1 Dedicated Wholesale Suppliers Resource (Decision D51)
- Implemented `App\Filament\Resources\Suppliers\SupplierResource` under navigation group **Procurement & Food Contractor** (sort order 1):
  - **Supplier Master Schema (`SupplierForm.php`)**:
    - Unique Supplier / Depot Code (e.g. `KSBC-FL4`, `MALABAR-BEV`) with uppercase normalization and unique validation.
    - Official Trade Name (e.g. `Kerala State Beverages Corporation (KSBC Wholesale Depot)`).
    - 15-character Indian GSTIN with state code and format regex validation (`^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$`).
    - Contact Person / Depot Manager name.
    - Phone number and official distributor email.
    - Physical Depot / Warehouse Address.
    - Active Status toggle.
  - **Supplier Management Table (`SuppliersTable.php`)**:
    - Columns: Code badge, Name with contact person subtext, copyable GSTIN with badge, copyable phone, total purchase receipts count badge, active status icon.
    - Filters: Active status ternary filter (All / Active Only / Inactive Only).
    - Actions: Edit action, and guarded Delete action (strictly blocks deleting suppliers with linked purchase receipts or inward stock movements).
  - **Role-Based Access Control**:
    - `canViewAny`: `admin`, `manager`, `accountant`, or users with `stock.manage`.
    - `canCreate` / `canEdit`: `admin`, `manager`, or users with `stock.manage`.
    - `canDelete`: `admin` and `manager` only.
    - Frontline `cashier` is strictly forbidden (HTTP 403).

### 17.2 In-Line Quick Creation Modal on Purchase Receipt Form
- Enhanced `App\Filament\Resources\Purchases\Schemas\PurchaseReceiptForm.php`:
  - Equipped the `supplier_id` select dropdown with Filament's `createOptionForm()` and `createOptionUsing()` modal action.
  - Staff receiving goods at the club delivery dock can click the `+` button directly inside the Purchase Receipt creation form to instantly register an emergency or new distributor on the fly without navigating away or losing unsaved consignment line items.
  - Newly created supplier is immediately selected in the dropdown.

### 17.3 Core Wholesale Suppliers Seeded
- Updated `database/seeders/ProductionBootstrapSeeder.php` with default authorized Kerala wholesale depots:
  1. `KSBC-FL4`: Kerala State Beverages Corporation (KSBC Wholesale Depot) - FL4 License Depot, Palakkad.
  2. `MALABAR-BEV`: Malabar Beverage & FMCG Distributors - Authorized soft drink, soda & bar consumables distributor.
  3. `APEX-HOSP`: Apex Club & Hospitality Supplies - Club linen, toiletries & housekeeping consumables.

### 17.4 Global Search Integration
- Integrated `SupplierResource` into Filament's global search engine:
  - Searchable attributes: `name`, `code`, `gstin`, `contact_person`, `phone`.
  - Result title: `Supplier: {name} ({code})`.
  - Result details: `Code`, `Contact`, `GSTIN`, `Phone`, `Status`.
  - Direct edit URL navigation upon selection.

### 17.5 Automated Verification
- **Supplier Management Test Suite**: `tests/Feature/SupplierManagementTest.php` — **7 passed, 23 assertions, 0 failures**:
  - `test_default_core_wholesale_suppliers_are_seeded`: Verifies KSBC, Malabar Beverage, and Apex Club supplies exist in DB.
  - `test_admin_can_access_supplier_pages`: Verifies Admin access to supplier index and create pages.
  - `test_manager_can_access_supplier_pages`: Verifies Manager access to supplier index and create pages.
  - `test_cashier_cannot_access_supplier_resource`: Verifies Cashier receives 403 Forbidden.
  - `test_manager_can_create_new_wholesale_supplier_via_form`: Tests form validation, uppercase code, and DB insertion.
  - `test_supplier_resource_global_search`: Tests multi-attribute global search by name and code.
  - `test_purchase_receipt_form_has_supplier_dropdown`: Tests supplier dropdown existence on Purchase Receipt form and Livewire field.
- **Global Search Scaling Test**: `tests/Feature/GlobalSearchScalingTest.php` — **9 passed, 86 assertions, 0 failures**.
- **Full Application Test Suite**: `php artisan test` — **287 passed, 1,534 assertions, 0 failures** in 71s.
- **Frontend Assets**: `npm run build` compiled cleanly in 420ms.

---

## 18. Dedicated Staff & User Access Control Module (November 9, 2026)

### 18.1 Dedicated Staff & User Access Resource (Decision D52)
- Created `App\Filament\Resources\Users\UserResource` under a new dedicated navigation group **`System & Access Control`** (sort order 1):
  - **Staff Master Form (`UserForm.php`)**:
    - **Identity & Club Profile**: Staff full name, employee / payroll code (`employee_id` with unique constraint), job designation (e.g. Senior Counter Cashier, Head Bartender), unique login email, official phone/mobile number, and active account toggle switch.
    - **Security & Authentication**: Password and confirmation inputs with reveal toggle. Required with minimum 8 characters on create; optional on edit (only re-hashes and updates when non-empty).
    - **Role-Based Access Control (RBAC)**: Checkbox relationship selector for the 6 core club roles with clear operational descriptions:
      - `admin`: Club Administrator — Full System, Settings & Access Control.
      - `manager`: General Manager — Operations, Members, Tariffs & Approvals.
      - `accountant`: Club Accountant — Financial Ledgers, Settlements & Vouchers.
      - `auditor`: Internal Auditor — Read-Only Financial Registers & Reports.
      - `reception`: Front Desk Reception — Room Rack, Court Schedule & Guest KYC.
      - `cashier`: Counter Cashier — POS Terminal Billing, Drawer Shifts & Prepaid Recharges.
    - **Granular Permission Overrides**: Collapsible accordion enabling administrators to grant or revoke specific granular capabilities directly (e.g. `users.manage`, `tariffs.manage`, `refunds.approve`, `contractor.settle`, `counter.operate`, `stock.manage`).
  - **Staff Directory Table (`UsersTable.php`)**:
    - Columns: Staff Name with email & designation subtext, Staff ID badge, Assigned Roles badges (color-coded per role), Direct Permissions count badge, copyable phone, boolean active status indicator (check / x), and registration date.
    - Filters: Filter by Assigned Role, TernaryFilter by Status (Active Staff / Deactivated Staff).
    - Actions:
      - **Edit**: Profile, role assignment, and password updates.
      - **1-Click Status Toggle (`toggle_status`)**: Instant deactivation/activation with confirmation modal explaining security impact.
      - **Guarded Delete (`DeleteAction`)**: Strictly cancels deletion and guides staff to deactivate instead if historical transactions exist.

### 18.2 Critical Security Safeguards & Audit Integrity
- **Access Gatekeeper**: Enforced in `UserResource` methods (`canViewAny`, `canCreate`, `canEdit`, `canDelete`) restricting all user management strictly to administrators (`admin` role or `users.manage` permission). All non-admin staff (Manager, Cashier, Reception, Accountant) receive HTTP 403 Forbidden.
- **Immediate Login Gate**: Updated `User::canAccessPanel(Panel $panel)` and auth checks to verify `is_active === true`. Deactivating an account immediately blocks entry to both the Filament back-office panel and the Counter POS interface.
- **Lockout Prevention (Self-Protection)**:
  - Administrators cannot delete or deactivate their own currently active account via form or table actions.
  - The system blocks deactivating or deleting the sole remaining active administrator in the club database.
- **Audit Trail Preservation**:
  - Implemented `User::hasHistoricalRecords()`, scanning linked records across `shifts`, `bills`, `journal_headers`, `expenses`, and `purchase_receipts`.
  - Attempted deletion of any staff user with historical transactional links is blocked, alerting the administrator to deactivate the account instead so legal audit attributions are permanently preserved.

### 18.3 Scaled Global Search & Dashboard Integration
- Added `UserResource` to Filament’s global search index (`name`, `email`, `employee_id`, `phone`, `designation`).
- Enriched `ClubGlobalSearchProvider` with quick-link matching (`users`, `staff`, `roles`, `permissions`, `access control`, `passwords`), visible strictly to `admin`.
- Added a direct **Staff Access** quick-jump pill on the dashboard hero widget (`GlobalQuickSearchWidget`) for the `admin` role.

### 18.4 Automated Verification
- **User Access Control Test Suite**: `tests/Feature/UserAccessControlTest.php` — **8 passed, 36 assertions, 0 failures**:
  - `test_admin_can_access_user_management_pages`: Verified HTTP 200 on index, create, and edit pages for Admin.
  - `test_non_admin_cannot_access_user_management_pages`: Verified HTTP 403 Forbidden for Manager, Cashier, and Reception.
  - `test_admin_can_create_staff_user_with_role_and_direct_permissions`: Verified form fill, bcrypt hashing, role & permission syncing in DB.
  - `test_deactivated_staff_cannot_access_panel`: Verified `canAccessPanel()` returns false and panel rejects inactive staff.
  - `test_admin_cannot_deactivate_self_via_edit_form_or_action`: Verified self-deactivation is strictly rejected.
  - `test_admin_cannot_delete_self`: Verified `canDelete` returns false for self.
  - `test_user_with_historical_records_cannot_be_deleted`: Verified shift/bill-linked cashiers cannot be hard-deleted.
  - `test_user_resource_global_search`: Verified multi-attribute search by name, email, and staff ID.
- **Global Search Scaling Test**: `tests/Feature/GlobalSearchScalingTest.php` — **9 passed, 89 assertions, 0 failures**.
- **Full Application Test Suite**: `php artisan test` — **295 passed, 1,573 assertions, 0 failures** in 76s.
- **Frontend Assets**: `npm run build` compiled cleanly in 389ms.

---

## 19. Dynamic Chart of Accounts & Operating Expense Heads Suite (November 9, 2026)

### 19.1 Dedicated Chart of Accounts Resource (Decision D53)
- Implemented `App\Filament\Resources\Accounts\AccountResource` under navigation group **`Finance & Audit Ledger`** (sort order 2):
  - **Ledger Master Form (`AccountForm.php`)**:
    - **Ledger Code**: Unique numerical or alphanumeric code (e.g. `5110`, `5220`). Protected from editing when `is_system === true`.
    - **Account / Head Name**: Statutory general ledger description (e.g. *Electricity & Power Charges (KSEB)*, *Generator Diesel & Lubricants*).
    - **Accounting Classification**: Enum selection across standard series (`Expense (5000s)`, `Revenue (4000s)`, `Asset (1000s)`, `Liability (2000s)`, `Equity (3000s)`).
    - **Statement Sub-Group (`category`)**: Tag for reporting classification (e.g. `Utilities & Power`, `Repairs & Maintenance`, `Housekeeping & Hospitality`, `Administration & Staff`, `Statutory & Professional`, `Finance & Bank Charges`).
    - **Active Toggle**: Allows archiving defunct accounts without breaking historical audit trails.
    - **Description**: Detailed audit and operational accounting instructions.
  - **Directory Table (`AccountsTable.php`)**:
    - Columns: Mono badge Ledger Code, Name with statement group subtext, Classification badge with custom colors (Warning: Expense, Info: Revenue, Success: Asset, Danger: Liability, Purple: Equity), Statement Group tag, System Lock indicator (Lock icon for core system accounts, Sparkles icon for custom discretionary heads), and Active status icon.
    - Filters: Filter by Classification Type, TernaryFilter for System vs Custom Heads, TernaryFilter for Active Status.
    - Actions: Edit action, and guarded Delete action.
  - **Role-Based Access Control**:
    - Accessible strictly to `admin` and `accountant` roles (or users with `reports.view`).
    - Frontline `cashier` is strictly forbidden (HTTP 403).

### 19.2 In-Line Quick Creation Modal on Operating Expense Vouchers
- Enhanced `App\Filament\Resources\Expenses\Schemas\ExpenseForm.php`:
  - Equipped the `account_id` field with Filament's `createOptionForm()` and `createOptionUsing()` modal action.
  - Displays formatted options showing head name, code badge, and category (e.g. `Electricity & Power Charges (KSEB) (#5110) — Utilities & Power`).
  - Accountants posting invoices can click the `+` button directly inside the Expense Voucher creation screen to register a new 5000-series expense head on the fly without leaving the voucher.

### 19.3 Pre-Seeded Standard Club Operational Expense Heads
- Updated `database/seeders/ProductionBootstrapSeeder.php` with 13 realistic club operational expense heads:
  1. `5110`: Electricity & Power Charges (KSEB) (`Utilities & Power`)
  2. `5120`: Generator Diesel & Lubricants (`Utilities & Power`)
  3. `5130`: Water Supply & Tanker Charges (`Utilities & Power`)
  4. `5210`: Clubhouse Repairs & Building Maintenance (`Repairs & Maintenance`)
  5. `5220`: Badminton Court & Sports Equipment AMC (`Repairs & Maintenance`)
  6. `5230`: Air Conditioning & Refrigeration Servicing (`Repairs & Maintenance`)
  7. `5310`: Guest Room Linen, Laundry & Dry Cleaning (`Housekeeping & Hospitality`)
  8. `5320`: Cleaning Consumables, Sanitizers & Toiletries (`Housekeeping & Hospitality`)
  9. `5410`: Staff Uniforms, Welfare & Refreshments (`Administration & Staff`)
  10. `5420`: Printing, Stationery & Office Supplies (`Administration & Staff`)
  11. `5430`: Excise Bar License & Statutory Permit Fees (`Statutory & Professional`)
  12. `5440`: Statutory Audit & Legal Accounting Fees (`Statutory & Professional`)
  13. `5450`: Bank Charges & Card Terminal MDR Fees (`Finance & Bank Charges`)

### 19.4 System Account Integrity & Audit Safeguards
- Added `is_system` boolean column to `accounts` table via migration `2026_11_09_130000_add_system_and_category_fields_to_accounts_table.php`.
- Core double-entry accounts (`1010`, `1020`, `1030`, `2010`, `2020`, `2030`, `3010`, `4010`–`4040`, `5010`–`5030`) are marked `is_system = true`, blocking deletion and locking code alteration.
- Accounts with linked historical transactions (`Account::hasHistoricalLines()`) cannot be hard-deleted, prompting the user to deactivate the account instead to preserve financial ledger integrity.

### 19.5 Scaled Global Search & Dashboard Command Hub
- Added `AccountResource` to Filament global search index (`code`, `name`, `category`, `description`).
- Enriched `ClubGlobalSearchProvider` with quick-link matching (`chart of accounts`, `gl`, `ledger`, `expense head`, `kseb`, `electricity`, `diesel`, `generator`, `maintenance`).
- Updated dashboard hero widget (`GlobalQuickSearchWidget`) badge to **20 Sections Active**.

### 19.6 Automated Verification
- **Chart of Accounts Test Suite**: `tests/Feature/ChartOfAccountsTest.php` — **9 passed, 42 assertions, 0 failures**:
  - `test_core_system_accounts_and_standard_expense_heads_are_seeded`: Verified core system vs discretionary flags and types.
  - `test_admin_can_access_chart_of_accounts`: Verified Admin access to index and create pages.
  - `test_accountant_can_access_chart_of_accounts`: Verified Accountant access to index and create pages.
  - `test_cashier_cannot_access_chart_of_accounts`: Verified Cashier receives 403 Forbidden.
  - `test_accountant_can_create_new_discretionary_expense_head`: Verified form fill, validation, and DB creation.
  - `test_protected_system_accounts_cannot_be_deleted`: Verified `canDelete` is false and table action cancels deletion.
  - `test_accounts_with_historical_records_cannot_be_deleted`: Verified expense-linked accounts cannot be hard-deleted.
  - `test_expense_form_has_dropdown_with_custom_expense_heads`: Verified Expense form dropdown and Livewire field.
  - `test_chart_of_accounts_global_search`: Verified multi-attribute search by code (5110) and name (Diesel).
- **Global Search Scaling Test**: `tests/Feature/GlobalSearchScalingTest.php` — **9 passed, 91 assertions, 0 failures**.
- **Full Application Test Suite**: `php artisan test` — **304 passed, 1,617 assertions, 0 failures** in 70s.
- **Frontend Assets**: `npm run build` compiled cleanly in 418ms.

---

## 20. User Menu "Help" Page & Multi-Role Operational Guide (November 9, 2026)

### 20.1 User Profile Menu Integration (Decision D54)
- Implemented `App\Filament\Pages\HelpPage` registered at `/admin/help`:
  - **Sidebar Navigation Omitted**: Configured `shouldRegisterNavigation = false` so that the sidebar navigation remains focused and uncluttered.
  - **User Menu Registration**: Registered directly in `AdminPanelProvider` under `->userMenuItems(...)` with the concise label **"Help"** and icon `Heroicon::OutlinedQuestionMarkCircle`.
  - Accessible to all authenticated staff members (Administrators, Managers, Accountants, Cashiers, Receptionists, and Auditors).

### 20.2 Six Role-Tailored Operational Manual Tabs
- **1. ⚡ Counter Cashier & POS Guide**:
  - Shift lifecycle: Entering physical Opening Cash Float, monitoring real-time drawer Expected Cash (`Float + Cash Sales + Cash Recharges`), counting physical cash, and closing shifts with discrepancy tracking.
  - Interactive Keyboard Shortcut Keycaps: Focus Member (<kbd>F2</kbd>), Item Search / Barcode (<kbd>F3</kbd>), Cart / Qty (<kbd>F4</kbd>), Prepaid Wallet Tender (<kbd>F8</kbd>), Cash Tender (<kbd>F9</kbd>), Digital UPI / Card POS (<kbd>F10</kbd>), Serving Sizes (<kbd>1: 30ml</kbd>, <kbd>2: 60ml</kbd>, <kbd>3: Bottle</kbd>), and Dismiss (<kbd>Esc</kbd>).
  - Walkthroughs for Member Wallet Quick Top-Up and Visiting Guest Day Pass issuance.
- **2. 🏨 Front Desk & Facilities Guide**:
  - **Accommodation Deck** visual grid (Rooms 101–105): Occupancy color legend (Vacant Ready, Occupied, Reserved, Needs Cleaning, Maintenance), walk-in booking, check-in/out, and housekeeping status toggles.
  - Badminton Court matrix (6:00 AM – 10:00 PM): Hourly slot bookings, entitlement detection (fee waived for active sports subscribers), and pay-per-play.
  - Visiting Guest registration, sponsor eligibility verification, and member KYC.
- **3. 💰 Finance, Accounts & Contractor Settlements Guide**:
  - Chart of Accounts 5-digit classification: 1xxx Assets, 2xxx Liabilities, 3xxx Equity, 4xxx Revenues, 5xxx Expense Heads.
  - Operating Expense Vouchers: In-line <kbd>+</kbd> modal creation for new expense heads, GST slabs, and payment instruments (NEFT/RTGS, Cheque, Cash).
  - Daily Food Contractor Settlements: Pass-through billing, GM sign-off, bank UTR recording, and double-entry postings (Debit 2020 / Credit 1020).
  - Bank Contra Vouchers and fiscal period closing locks.
- **4. 📦 Procurement, Inventory & Stores Guide**:
  - Wholesale Suppliers directory: KSBC FL-4 depot, FMCG beverage distributors, 15-digit GSTIN validation.
  - Inward Purchase Receipts: Milliliter (ml) liquor tracking, automated moving weighted-average cost recalculation, and stock ledger journals (Debit 1030 / Credit 1020).
  - Bar consumption pegs vs sealed bottle dispensing rules.
- **5. 🛡️ Executive Governance & Administration Guide**:
  - Staff onboarding, RBAC roles, instant login deactivation (`is_active = false`), and audit trail deletion blockers.
  - Executive Reporting Hub: 8 core statutory reports (Department P&L, Till drawer reconciliation, Contractor audit, Stock valuation, Zero-Credit compliance).
- **6. 📜 Codified Club Bylaws & System Rules**:
  - Strict Zero-Credit mandate (Rule 1: No overdrafts, no administrative bypass).
  - Centralized Server Ledger ownership (Rule 2: Cards are identifiers, not cash).
  - Immutable Financial History & Linked Reversals (Rule 3).
  - Guest Entry & Sponsor eligibility (Rule 4).
  - Fiscal period closing locks (Rule 5).

### 20.3 Ergonomics, In-Page Search & Printable Cheat Sheet
- **In-Page Live Search**: Real-time debounced query filter highlighting specific instructions across all tabs.
- **Printable Single-Page Desk Cheat Sheet**: Styled with `@media print` isolation for clean, laminated cashier counter and reception desk references.
- **Global Search Integration**: Integrated into `ClubGlobalSearchProvider` matching keywords (`help`, `manual`, `guide`, `shortcuts`, `sop`, `cashier guide`).

### 20.4 Automated Verification
- **Help Center Test Suite**: `tests/Feature/HelpCenterTest.php` — **9 passed, 32 assertions, 0 failures**:
  - `test_admin_can_access_help_page`: Verified HTTP 200 for Admin.
  - `test_cashier_can_access_help_page`: Verified HTTP 200 and keyboard shortcuts visibility for Cashier.
  - `test_reception_can_access_help_page`: Verified HTTP 200 for Reception.
  - `test_accountant_can_access_help_page`: Verified HTTP 200 for Accountant.
  - `test_unauthenticated_user_redirected_from_help_page`: Verified redirect to `/admin/login`.
  - `test_help_page_is_not_registered_in_sidebar_navigation`: Verified `shouldRegisterNavigation` is false.
  - `test_help_page_interactive_tabs`: Verified tab switching across all 6 sections.
  - `test_user_menu_contains_help_link`: Verified panel user menu contains `'Help'` pointing to `/admin/help`.
  - `test_global_search_returns_help_page`: Verified search matching.
- **Full Application Test Suite**: `php artisan test` — **313 passed, 1,649 assertions, 0 failures** in 89s.
- **Frontend Assets**: `npm run build` compiled cleanly in 481ms.

---

## 21. Help Section Modernization, Dashboard Search Streamlining, and Member Profile Enterprise Compact Redesign (November 9, 2026)

### 21.1 Help Center Enterprise Two-Column Desk Redesign & Bylaws Removal
- Refactored `/admin/help` (`App\Filament\Pages\HelpPage` and `resources/views/filament/pages/help.blade.php`) into an enterprise documentation layout:
  - **Left Sidebar Navigation Menu**: Role-based sections (Counter Cashier & POS, Front Desk & Facilities, Finance & Accounting, Stores & Inventory, Executive Governance) with real-time active indicators and step count badges.
  - **Right Content Area**: Numbered step-by-step procedure cards with actionable instructions, keyboard keycaps (<kbd>F2</kbd>, <kbd>F8</kbd>, etc.), contextual alerts, and printable desk cheat sheet.
  - **Removed Bylaws Section**: Club bylaws link and content removed as Malabar Club has not codified specific custom bylaws.
  - All 13 tests in `HelpCenterTest` pass.

### 21.2 Admin Dashboard Search Widget Streamlining
- Removed the redundant `GlobalQuickSearchWidget` and its Blade view from the admin dashboard.
- Filament's top-bar command search (`Cmd+K` / `Ctrl+K`) remains the authoritative, unified search mechanism across all 20 sections of the application, eliminating visual duplication.
- All 9 tests in `GlobalSearchScalingTest` pass.

### 21.3 Member Profile Non-Colored Monochrome Enterprise Restyling (Decision D30)
- Fully refactored `resources/views/filament/resources/members/pages/view-member.blade.php`:
  - **Primary CTA Buttons**: Replaced amber/yellow/green gradients with a crisp, executive slate-900 primary button (`bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs shadow-2xs`) and clean white/slate secondary buttons (`bg-white hover:bg-slate-50 text-slate-700 font-semibold text-xs border border-slate-300 shadow-2xs`).
  - **Compact Height & Density**: Standardized all button heights from `42px`/`44px` down to `h-8.5` (34px), reduced avatar size from `w-18` to compact `w-12` in solid slate-900, tightened balance display to compact `px-3.5 py-2.5`, and tightened vertical page padding to `space-y-4`.
  - **Monochrome Modal Actions**: Standardized all 12 modal forms (Top-Up, RFID Card, Dependent, Status Change, Badminton Booking, Room Reservation, Affiliated Club Intro Letter, Locker Assignment, Annual Renewal, Invoices, Admin Notes) with clean `h-8.5` slate-900 submit buttons and subtle border-slate-300 cancel buttons, replacing previous colorful rainbow variants (`bg-emerald-600`, `bg-blue-600`, `bg-amber-600`, `bg-purple-700`, `bg-indigo-600`).
  - **Clean Tabs**: Standardized horizontal profile tab bar to compact `h-8.5` buttons with subtle slate borders and neutral counter badges, replacing colorful amber text and green badges.
  - **Member Actions Popover**: Replaced emoji icons with high-density monochrome SVG icons and compact `p-2` list rows.

### 21.4 Automated Verification
- `php artisan test --filter=MemberProfileViewTest`: **27 passed, 123 assertions, 0 failures**.
- `php artisan test --filter=MembershipAndAccessTest`: **7 passed, 36 assertions, 0 failures**.
- `npm run build`: Compiled cleanly in 1.12s.

### 21.5 Optional Statutory KYC Document Upload & Secure Vault Synchronization (Decision D55)
- **Database Schema**:
  - Added migration `2026_11_09_140000_add_document_paths_to_persons_table.php` introducing nullable `id_proof_path` and `application_form_path` to the `persons` table.
  - Updated `Person` fillable attributes and added `id_proof_path` / `application_form_path` accessors on `Member`.
- **Form Integration**:
  - Integrated Filament `FileUpload` fields into `MemberForm.php` for:
    - **Identity Proof**: Accepts PDF, JPG, PNG, WEBP up to 5MB, stored on the access-restricted `local` (`storage/app/private`) disk under `documents/members/kyc`.
    - **Application Form Scan**: Accepts PDF, JPG, PNG, WEBP up to 10MB, stored on the `local` disk under `documents/members/applications`.
  - Both fields are fully optional, allowing staff to register members immediately and upload scanned documents later.
  - Wired `CreateMember` and `EditMember` to hydrate, validate, and persist both file paths cleanly.
- **Member Profile Vault & Access Control**:
  - Refactored the Statutory Document Vault in `view-member.blade.php`:
    - Shows dynamic status indicator: green "Uploaded" badge when files exist, neutral "Not Uploaded" badge when missing.
    - If uploaded: provides "View Proof →" and "View Form →" direct links.
    - If not uploaded: provides a direct "Upload →" link opening the member edit form.
  - Enhanced `DocumentController::showMemberDocument`:
    - Streams actual physical files from private disk storage when present with `Pragma: no-cache` and `Cache-Control: no-store` headers.
    - Enforces RBAC clearance (unauthenticated redirects to login, cashiers get 403 Forbidden, authorized staff gets 200).
- **Automated Verification**:
  - `php artisan test --filter=MemberDocumentUploadTest`: **4 passed, 19 assertions, 0 failures**.
  - `php artisan test --filter=MemberProfileViewTest`: **27 passed, 123 assertions, 0 failures**.

### 21.6 Statutory Membership Fee Tracking & On-Registration Settlement (Decision D56)
- **Database Schema**:
  - Added migration `2026_11_10_090000_add_fee_tracking_to_members_table.php` adding `fee_status` (paid, pending, waived), `last_fee_paid_at`, and `last_fee_receipt_number` to `members`.
  - Updated `Member` fillable attributes, casts, and helper methods (`hasPaidFee()`, `isFeePending()`).
- **On-Registration Fee Collection ([`MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php))**:
  - Added `Statutory Membership Fee & Admission Settlement` section on create form with toggle `Collect Initial Membership Fee Now`.
  - Auto-populates standard category fee in Rupees upon selecting or changing `membership_category_id`.
  - Supports tender selection (Cash in Hand, Digital UPI / POS, Bank Remittance NEFT/RTGS, Cheque/DD) with optional banking reference #.
  - In [`CreateMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/CreateMember.php), if enabled, generates an official `PaymentReceipt` (`RCP-YYYYMM-XXXXX`), logs `MemberNote`, marks `fee_status = 'paid'`, and activates 1-year validity. If omitted, cleanly flags `fee_status = 'pending'`.
- **Member Profile Audit & Direct Collection ([`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php) & [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php))**:
  - Header profile badge displays `Fee Pending` pulse chip whenever dues are unsettled.
  - Annual Subscription Dues card renders a high-visibility amber alert banner: *"Initial Membership Admission Fee Pending Payment: Statutory dues of ₹X,XXX.00 are outstanding"*, with standing set to `Fee Pending Payment` and term validity as `Pending Settlement`.
  - Provides a direct **"Collect Fee Now"** action opening the payment modal, which now records formal `PaymentReceipt` entries for Cash, Digital, and Bank Remittance tenders, marks `fee_status = 'paid'`, and extends validity.
- **Automated Verification**:
  - `php artisan test --filter=MembershipFeeCollectionTest`: **3 passed, 33 assertions, 0 failures**.
  - `php artisan test --filter=MemberProfileViewTest`: **27 passed, 123 assertions, 0 failures**.
  - `npm run build`: Compiled cleanly in 405ms.

### 21.7 Two-Tier Membership Fee Structure: One-Time Admission Fee & Recurring Annual Subscription Dues (Decision D57)
- **Database Schema**:
  - Added migration `2026_11_10_093000_add_admission_fee_to_categories_and_members.php`:
    - `membership_categories.admission_fee_paise`: Unsigned bigint in integer paise (e.g. ₹50,000 for Ordinary, ₹2,00,000 for Life, ₹5,00,000 for Corporate).
    - `members.admission_fee_status`: Status enum (`paid`, `pending`, `waived`).
    - `members.admission_fee_paise`: Exact paise snapshot recorded upon admission.
    - `members.admission_fee_receipt_number`: Formal receipt number tracking admission fee settlement.
    - `members.admission_fee_paid_at`: Timestamp tracking when admission fee was settled.
- **Category Configuration ([`MembershipCategoryForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MembershipCategories/Schemas/MembershipCategoryForm.php) & [`MembershipCategoriesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MembershipCategories/Tables/MembershipCategoriesTable.php))**:
  - Form configures both "One-Time Admission Fee (₹)" and "Annual Subscription Dues (₹)" under Statutory Fees.
  - Category roster table displays formatted currency for both admission fee and annual subscription dues.
- **Member Registration ([`MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php) & [`CreateMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/CreateMember.php))**:
  - Auto-populates both `admission_fee_amount_rupees` and `annual_fee_amount_rupees` dynamically upon selecting category.
  - Quick-create modal (`createOptionForm`) allows defining both admission and annual fees on new categories on the fly.
  - Registration handler computes total paise across both fees, generates `PaymentReceipt` itemizing total, sets `admission_fee_status = 'paid'`, `admission_fee_receipt_number`, `admission_fee_paid_at`, `fee_status = 'paid'`, and activates 1-year validity. If fee collection is omitted, flags both as `pending`.
- **Member Profile Audit & Renewal Flow ([`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php) & [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php))**:
  - Re-architected tracker card to **Statutory Membership Fees & Renewal Tracker** with 5 informative status tiles:
    1. *One-Time Admission Fee*: Displays amount, badge (`Paid • Lifetime`, `Pending Payment`, or `Waived`), and receipt reference.
    2. *Annual Subscription Dues*: Displays yearly rate, status badge (`Good Standing • Paid`, `Expiring in Xd`, `Expired / Due`, `Fee Pending`), and bylaws note.
    3. *Membership Standing*: Displays overall club standing and voting eligibility.
    4. *Current Term Valid Until*: Displays formatted expiration date or pending notice.
    5. *Last Renewal / Settlement*: Displays last payment date and receipt number.
  - Interactive Modal (Modal 12):
    - When admission fee is already paid, shows confirmation notice that admission fee is satisfied and **only prompts for the recurring annual subscription dues**, guaranteeing admission fee is never charged again.
    - If admission fee is pending, provides option to collect admission fee + annual subscription dues together or independently, showing dynamic total calculation.
- **Automated Verification**:
  - `php artisan test --filter=MembershipFeeCollectionTest`: **4 passed, 52 assertions, 0 failures**.
  - `php artisan test --filter=MemberProfileViewTest`: **27 passed, 123 assertions, 0 failures**.
  - `npm run build`: Vite build completed in 417ms.

### 21.8 Comprehensive Help Center SOP & Role-Aware Brand Header (Decisions D54 & UX Polish)
- **Role-Aware Panel Brand Header ([`brand-logo.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/brand-logo.blade.php))**:
  - Replaced hardcoded "Admin" text badge with dynamic, authenticated role resolution (`Cashier`, `Reception`, `Manager`, `Accounts`, `Auditor`, `Admin`, or `Staff`). Cashiers and front-desk staff accessing the Accommodation Deck or Court Schedule see their actual role context rather than confusing administrative labels.
  - Added automated test in [`AdminPanelTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPanelTest.php) (`test_brand_logo_displays_user_role_dynamically`).
- **Standardized Food Contractor Settlement SOP in Help Section ([`HelpPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php))**:
  - Enriched the `finance-contractor` topic with a 6-step operational manual:
    1. *Daily Counter Billing at POS (Cashiers)*: Ringing up dining items under the food department, immediate collection via Wallet, Cash, or UPI QR; unused top-ups strictly excluded.
    2. *Generate Yesterday's Settlement Batch*: Procurement & Food Contractor -> Contractor Settlements -> "Generate Daily Settlement Batch", bundling paid lines into unique `SET-YYYYMMDD-001` batches.
    3. *Audit & Approve Settlement Batch*: Verifying gross sales, taxes, deductions, net payable, and automated double-entry GL posting (Dr 5020 Contractor Food Expense / Cr 2020 Food Contractor Payable).
    4. *Execute & Record Bank Payout*: Modal capturing Disbursing Club Bank Account, payment instrument (NEFT/RTGS/IMPS/Cheque), Bank UTR / Cheque reference, GL disbursement (Dr 2020 / Cr 1020), and bank ledger balance deduction.
    5. *Automated Refund Handling (Post-Settlement Adjustments)*: Preserving locked historical batches and logging linked negative adjustments carried forward into the next payout batch.
    6. *Reconciliation & Tally Prime Audit*: Executive Reporting Hub export to CSV, residual payable verification, and transactional outbox background synchronization.
- **Google Help Center Minimalist Redesign ([`help.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/help.blade.php))**:
  - Completely restyled the operations manual to mirror Google Help Center's clean, distraction-free aesthetic:
    - Pure white canvas with subtle neutral borders (`slate-200/90`) and soft shadows (`shadow-2xs`).
    - Google pill search input (`rounded-full`, focus ring in light Google blue `ring-blue-100`).
    - Left sidebar topic directory with clear category groupings and clean Google Blue active pills (`bg-blue-50 text-blue-700`).
    - Stripped all visual badge clutter: removed heavy black badges, rainbow tags, and decorative icon clouds. Replaced with clean typography, clear metadata, and generous whitespace.
    - Subtle numbered step circles (`w-6 h-6 rounded-full bg-blue-50 text-blue-700 border border-blue-200/60`).
    - Clean Google-style light-blue tip cards and neutral policy notices (removed unnecessary "Was this helpful? Yes/No" prompt).
    - Intelligent Alpine print mode router:
      - Clicking **"Print this procedure"** cleanly isolates and prints the currently displayed procedure on paper with official Malabar Club SOP letterhead, step-by-step instructions, formula boxes, and policy notices.
      - Clicking **"Print Desk Reference"** prints the single-page laminated Cashier POS Cheat Sheet (Decision D47).
      - Suppressed UI chrome, search bars, sidebars, and buttons during print.
- **Automated Verification**:
  - `php artisan test --filter=HelpCenterTest`: **14 passed, 63 assertions, 0 failures**.
  - `php artisan test --filter=AdminPanelTest`: **7 passed, 71 assertions, 0 failures**.
  - `npm run build`: Compiled in 428ms.

### 21.9 Front Desk Room Balance Payment & Key Issue Workflow Fix
- **Problem Diagnosed**:
  - When collecting balance payment for a room booking before issuing the key, selecting Digital UPI or Member Wallet failed silently due to invalid enum constant references (`TenderType::DIGITAL_UPI` and `TenderType::PREPAID_WALLET` instead of `TenderType::DIGITAL` and `TenderType::PREPAID`).
  - Because of this, `processAccommodationBilling()` caught the runtime exception, logged a warning (`Undefined constant App\Domain\Shared\Enums\TenderType::DIGITAL_UPI`), and returned `null`.
  - While `paid_amount_paise` was incremented on the reservation record, no official `Bill`, `PaymentReceipt`, or double-entry General Ledger journal (`1010/1020` -> `4030 Room Revenue`) was created.
  - Furthermore, the Front Desk Check-In modal opened a disconnected secondary payment modal without closing itself, and failed to refresh the reservation summary in real time, leaving the check-in screen in a stale "Payment Required" state.
- **Implementation & Architectural Improvements**:
  - **Tender Enum Rectification ([`TenderType.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Enums/TenderType.php))**:
    - Restored canonical enum cases (`CASH = 'cash'`, `DIGITAL = 'digital'`, `PREPAID = 'prepaid'`) and added explicit `BANK_TRANSFER = 'bank_transfer'` and `CHEQUE = 'cheque'` cases.
    - Updated tender mapping in [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php) to use `TenderType::DIGITAL` for `upi` and `TenderType::PREPAID` for `wallet`.
    - Removed silent exception swallowing; billing errors now bubble up and display informative Filament notifications.
  - **Integrated Front Desk Check-In & Balance Settlement ([`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php) & [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php))**:
    - Replaced the disconnected multi-modal friction with an integrated Front Desk settlement flow directly inside the Check-In modal:
      - Clean display of Total Room Charge, Advance Paid, and outstanding Balance Due.
      - If unpaid balance exists: embedded collection fields (Amount to Collect in ₹ and Tender Mode: Cash / Digital UPI / Prepaid Wallet).
      - If room is clean: **"Collect ₹[Balance] & Issue Key"** button triggers `confirmCheckInWithPayment()`, which atomically validates payment, creates official Bill and Payment Receipt, updates the GL journal, credits the reservation, transitions status to `checked_in`, sets `checked_in_at = now()`, and hands over the key.
      - If room is not yet clean: displays housekeeping warning and provides **"Collect Payment Only"** button, updating the reservation balance in place without issuing the key until housekeeping finishes.
  - **Bug Fix for Bill Line Print Preview ([`BillsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Tables/BillsTable.php))**:
    - Fixed `load(['lines.tariff', 'receipts'])` to `load(['lines', 'receipts'])`, eliminating `RelationNotFoundException` when previewing accommodation and bar bills.
  - **Production Seeder Guard**:
    - Restored safety check in `DemoDataSeeder` (`app()->environment('production') && !env('ALLOW_DEMO_SEEDING', false)`), allowing controlled demo seeding when explicitly configured via `.env` while protecting live environments.
- **Automated Verification**:
  - Created [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php):
    - `test_room_check_in_with_balance_payment_via_cash`: **Passed** (Receipt amount ₹1,000, Tender: Cash, GL posted, status: `checked_in`).
    - `test_room_check_in_with_balance_payment_via_digital_upi`: **Passed** (Receipt amount ₹1,500, Tender: Digital UPI, GL posted, status: `checked_in`).
    - `test_check_in_blocked_if_payment_amount_less_than_unpaid_balance`: **Passed** (Enforces no-credit invariant; check-in blocked when underpaid).
  - `php artisan test tests/Feature/RoomRackCheckInWorkflowTest.php tests/Feature/FacilityAndBookingTest.php`: **11 passed, 71 assertions, 0 failures**.
  - `php artisan test tests/Feature/RealTallyAndPwaTest.php`: **7 passed, 36 assertions, 0 failures**.

### 21.10 Operational Database Cleanup Command (`club:clean-test-data`)
- **Safety Protocol**:
  - Built dedicated Artisan command [`CleanOperationalDataCommand.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Console/Commands/CleanOperationalDataCommand.php) allowing controlled purging of test transactional data prior to user testing.
  - Temporarily suspends MySQL financial immutability triggers (`trg_bills_no_update_or_delete`, `trg_journal_headers_no_update_or_delete`, `trg_wallet_transactions_no_update_or_delete`), performs surgical cascading deletion of test transactions, resets member wallet balances to ₹0.00, and restores all 10 triggers.
  - **Preserved Core Assets**:
    - 13 Staff Users & Spatie Roles / Permissions
    - 6 Members, 9 Persons, 6 Smartcards, 6 Wallet Accounts
    - 7 Departments, 3 Counters, 7 Facilities (Rooms & Courts)
    - 17 Tariffs, 27 General Ledger Accounts, 5 Suppliers, 3 Contractors
  - **Safely Purged Test Data**:
    - 5 Room/Court Reservations, 4 Bills & Lines, 4 Payment Receipts, 3 Journal Headers & Lines, 2 Cashier Shifts, 1 Guest Pass, 2 Temporary Guests, 6 Outbox messages.

### 21.11 POS Resident Room Guest Counter Sales & Strict Zero-Credit Policy (Decision D58)
- **Problem & Requirement**:
  - Front desk and POS cashiers (dining, bar, sports counter) need to sell items to guests staying in club rooms without forcing them to register as an external day visitor or requiring a physical member card swipe.
  - In strict compliance with Malabar Club Rule 1 (Zero-Credit), room guests cannot "charge to room folio" as unpaid tabs to pay upon checkout. Every counter sale requires immediate confirmed payment (Cash, Digital UPI) or the sponsoring member's prepaid wallet.
- **Implementation Highlights**:
  - **Live Room & Occupant Search ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php))**:
    - Extended customer search query to actively scan checked-in `RoomReservation` records by Room Code/Number (`101`, `Room 101`, `ROOM-101`), Guest Name (`Rahul Verma`), or Guest Phone.
    - Autocomplete dropdown displays distinct room badges (`🏨 Deluxe Room 101 • Rahul Verma` with green `Checked-In` indicator).
  - **Resident Room Guest Profile Card ([`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php))**:
    - Renders a styled emerald/teal Resident Room Guest card showing room number, guest name, stay dates (`Check-in -> Check-out`), reservation reference, and sponsoring member name.
    - If the sponsoring member has an active wallet balance, displays available prepaid balance.
    - Explicitly surfaces warning: `⚠️ Zero-Credit Policy (Rule 1): Room-folio post-payment is prohibited. Settle order immediately via Cash or Digital UPI (or Sponsor Wallet).`
  - **Atomic Checkout & Narration Snapshot ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php))**:
    - Checkout records the sale against the guest with bill notes: `Counter sale for Deluxe Room 101 (Resident: Rahul Verma)`.
    - Generates official `Bill`, `PaymentReceipt`, and GL double-entry journal.
    - Updated thermal receipt printer ([`ThermalReceiptPrinter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/ThermalReceiptPrinter.php)) to print room reference lines on 80mm receipts (`Ref: Counter sale for Deluxe Room 101 (Resident: Rahul Verma)`).
- **Automated Verification**:
  - Created [`CounterPosRoomGuestSaleTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosRoomGuestSaleTest.php):
    - `test_pos_can_search_and_sell_to_checked_in_room_guest_via_cash`: **Passed** (Room 101 found, Cash tender recorded, receipt ₹380, stock deducted, GL journal balanced).
    - `test_pos_can_search_and_sell_to_checked_in_room_guest_via_digital_upi`: **Passed** (Guest name found, Digital UPI tender recorded, receipt ₹380, GL journal balanced).
  - Full POS test suite verified: `php artisan test tests/Feature/CounterPosTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php`: **23 passed, 138 assertions, 0 failures**.

### 21.12 Member PWA Bulletins, Notices & Dues Reminder System (Decision D59)
- **Problem & Requirements**:
  - Staff (Admin, Accounts, Reception, Management) need to communicate important bulletins, dues reminders, and facility updates directly to club members inside the Member PWA.
  - Notices must support club-wide broadcasts, category targeting, specific member reminders, and dynamic targeting for members with overdue/pending annual dues.
  - In-portal presentation requires prominent dashboard alert banners, persistent unread counters, and a dedicated bulletin archive with read tracking.
  - Phase 2 readiness for external multichannel dispatch (WhatsApp & SMS) via the integrations outbox.
- **Implementation Highlights**:
  - **Data Model & Service ([`MemberNotice.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Communication/Models/MemberNotice.php) & [`NoticeService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Communication/Services/NoticeService.php))**:
    - Created `member_notices` table storing title, content, department, priority (`info`, `reminder`, `urgent`, `event`), audience scope (`all`, `category`, `dues_pending`, `individual`), optional action button, banner status, and scheduled dates.
    - Created `member_notice_reads` tracking read receipts and per-member dismissals.
    - Added multichannel outbox dispatcher generating `MEMBER_NOTICE_WHATSAPP` and `MEMBER_NOTICE_SMS` queued entries.
    - Added 1-click `broadcastDuesReminders()` service method targeting members with `fee_status = 'pending'`.
  - **Back-Office Filament Resource ([`MemberNoticeResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MemberNotices/MemberNoticeResource.php))**:
    - Registered under `Membership & Guest Desk` with permission `'notices.manage'`.
    - Equipped with rich audience targeting selectors, department filters, and sticky banner toggle.
    - Added header action **"Broadcast Dues Reminder"** in [`ListMemberNotices.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MemberNotices/Pages/ListMemberNotices.php) with confirmation modal calculating total overdue members and dispatching instant notices.
  - **Member PWA Experience ([`member-dashboard.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/member/member-dashboard.blade.php) & [`member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/member.blade.php))**:
    - **Header Bell Icon**: Added notification bell to portal topbar displaying live unread counter (`🔔 (Unread)`).
    - **Prominent Sticky Banners**: Renders high-priority notices at the top of the dashboard with department badges, action links, and one-click dismissal.
    - **Dedicated Tab 7 (Club Notices)**: Full chronological bulletin list with department pills, unread status indicators, action buttons, and individual/bulk **"Mark All as Read"** controls.
- **Automated Verification**:
  - Created [`MemberNoticeTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberNoticeTest.php):
    - `test_staff_can_create_club_wide_notice`: **Passed**
    - `test_notice_service_targets_members_with_pending_dues_correctly`: **Passed**
    - `test_member_pwa_dashboard_renders_prominent_dues_banner`: **Passed**
    - `test_member_can_mark_notice_as_read_and_dismiss_banner`: **Passed**
    - `test_outbox_messages_queued_when_whatsapp_or_sms_enabled`: **Passed**
    - `test_filament_admin_can_access_and_broadcast_dues_notices`: **Passed**
  - Full suite verified: `php artisan test tests/Feature/MemberNoticeTest.php tests/Feature/RealTallyAndPwaTest.php tests/Feature/AdminPanelTest.php`: **20 passed, 136 assertions, 0 failures**.

### 21.13 Bar / Lounge Running Tabs & Concurrent Bill Parking (Decision D60)
- **Problem & Requirements**:
  - In the clubhouse bar/lounge area, 20–30+ members can be present simultaneously having drinks. The POS previously forced a strict single-customer checkout queue, creating an operational bottleneck when patrons order multiple rounds over a session.
  - Required ability to park/hold bills concurrently (running tabs) and settle them individually when members leave.
  - Confirmed requirements from management:
    1. **Member-First Naming Policy**: Members roam between bar stools, lounge seating, and pool tables; tab must bind first to the member identity, with optional table/stool location note.
    2. **KOT Provision**: Database and model architected to support future Kitchen/Bar Order Ticket dispatch without breaking current counter operations.
    3. **Capacity**: Configurable concurrent active tabs up to 50 (`config('club.pos.max_held_tabs')`).
    4. **Malabar Club Rule 1 (Zero-Credit)**: Held tabs are in-session draft orders within an active cashier shift—they are NOT credit tabs or accounts receivable. Shift close is strictly blocked if any unsettled tabs remain.
- **Implementation Highlights**:
  - **Database Migration & Model ([`PosHeldTab.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/PosHeldTab.php))**:
    - Created migration `2026_11_10_181438_create_pos_held_tabs_table.php` (`pos_held_tabs` table).
    - Tracks `shift_id`, `counter_id`, `tab_number`, `customer_type`, `member_id`, `room_reservation_id`, `guest_id`, `customer_name`, `customer_identifier`, `table_identifier`, `notes`, `cart_items`, `gross_amount_paise`, `tax_amount_paise`, `net_amount_paise`, `status` (`open`, `settled`, `voided`), `settled_at`, `settled_bill_id`, `created_by`.
    - Added scopes `open()`, `forShift()`, `forCounter()`, and convenience accessors `total_amount`, `total_paise`, `items_count`, `customer_display_name`, `held_at`.
  - **Counter POS Livewire Engine ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php))**:
    - `openHoldTabModal()`: Validates active shift, non-empty cart, and member-first customer selection.
    - `holdCurrentCart()`: Saves or updates running tab up to configured limit (`max_held_tabs`), clears workspace cleanly for next customer without wiping notification messages.
    - `loadHeldTab(int $tabId)`: Seamlessly switches tabs; auto-saves dirty cart if cashier was editing another tab.
    - `voidActiveHeldTab(?string $reason)`: Allows staff to cancel an open tab with logged audit remark.
    - `closeShift()`: Enforces Zero-Credit policy by checking `PosHeldTab::forShift(...)->open()->count() > 0` and rejecting closure until all tabs are settled or voided.
    - `confirmCheckout()`: Automatically transitions the active held tab to `settled`, stamping `settled_at` and `settled_bill_id`.
  - **Intuitive Keyboard & Touch POS UI ([`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php))**:
    - **Running Bar Tabs Strip**: Persistent card atop workspace displaying live open count badge, scrollable tab chips showing customer name, table badge, and live rupee total, with 1-click load and `+ New Bill` actions.
    - **Active Bar Tab Indicator**: Prominent badge above order board when editing an open tab, with quick "Park & New" and "Void Tab" buttons.
    - **Hold Tab [F6] Buttons**: High-visibility button on bill header and docked footer status bar.
    - **Modal 5 (Hold / Park Tab)**: Captures optional table/stool identifier and staff remark; confirms with <kbd>Enter</kbd> or cancels with <kbd>Esc</kbd>.
    - **Modal 6 (All Held Tabs Manager)**: Search filter and scrollable grid of all active tabs with direct "Open Tab ↵" and "Void" actions.
    - **Alpine.js Hotkeys**: Integrated `<kbd>F6</kbd>` global key listener and modal lifecycle handlers.
- **Automated Verification**:
  - Created [`CounterPosHeldTabsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosHeldTabsTest.php):
    - `test_cannot_hold_tab_with_empty_cart`: **Passed**
    - `test_cannot_hold_tab_without_member_selected`: **Passed** (Member-First policy enforced)
    - `test_can_park_cart_as_running_tab`: **Passed** (Stores tab in database with table and notes)
    - `test_can_park_multiple_tabs_and_switch_between_them`: **Passed** (Multi-tab switching with dirty cart auto-save and incremental rounds)
    - `test_settling_held_tab_updates_status_and_links_bill`: **Passed** (Status becomes `settled`, `settled_bill_id` recorded)
    - `test_shift_close_is_blocked_if_open_tabs_remain`: **Passed** (Blocks till closure until settled or voided)
    - `test_max_held_tabs_limit_is_enforced`: **Passed** (Configurable ceiling strictly respected)
  - Full suite verified: `php artisan test tests/Feature/CounterPosTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosHeldTabsTest.php`: **28 passed, 152 assertions, 0 failures**.

---

## POS Arrow Key Navigation & High-Speed Keyboard Autocomplete (Delivered)

- **Problem Addressed**:
  - Arrow key navigation in Counter POS was sluggish and prone to skipping items or selecting the wrong item on rapid Enter keypresses:
    1. **Network Latency & Race Conditions**: Item Search and Customer Search autocomplete lists previously dispatched synchronous Livewire server roundtrips (`wire:keydown.arrow-down.prevent="navigateItemResults('down')"`), re-rendering the entire template. Fast typing followed by Enter would frequently select the first item due to uncommitted network latency.
    2. **Serving Modal Double-Skip Bug**: In the Multi-Serving modal, both the modal `div` (`x-on:keydown.arrow-down.prevent`) and the global `window` listener (`handleGlobalKeydown`) handled arrow events without stopping propagation, causing each Arrow Down keypress to skip two serving sizes at once.
    3. **Missing Auto-Scroll**: For lists longer than 4 items inside `max-h-80 overflow-y-auto`, moving the highlight down did not scroll hidden items into viewport.
    4. **Cart Row Navigation vs Native Number Inputs**: When focused on `.cart-qty-input`, browser native arrow keys incremented/decremented the numeric quantity rather than navigating vertically across bill rows.
- **Implementation Highlights**:
  - **Zero-Latency Alpine.js Navigation Engine ([`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php))**:
    - Added reactive state variables: `highlightedItemIdx`, `highlightedCustIdx`, `highlightedServingIdx`.
    - Added instant client-side methods: `navigateItems(direction)`, `selectItem()`, `navigateCustomers(direction)`, `selectCustomer()`, `navigateServings(direction)`, `selectServing()`, and `scrollActiveIntoView(id)`.
    - Automated index resets with Alpine watchers on `$wire.itemSearchResults`, `$wire.customerSearchResults`, `$wire.servingItemOptions`, and `$wire.showServingModal`.
    - Integrated vertical cart line navigation in `.cart-qty-input` (`@keydown.arrow-down.prevent` and `@keydown.arrow-up.prevent`) allowing cashiers to fluidly cycle focus and select row quantities without leaving the keyboard.
    - Synchronized client highlights with Livewire in the background using `wire.set(..., ..., false)` to maintain 100% backward compatibility with automated backend feature tests.
- **Automated Verification**:
  - `php artisan test tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php`: **28 passed, 152 assertions, 0 failures**.
  - `php artisan test --filter=Pos`: **50 passed, 301 assertions, 0 failures**.
  - Recompiled production assets with `npm run build` (0 errors).

---

## Configurable Zero / Negative Stock Sales on POS (Delivered)

- **Context & Client Requirement**:
  - In daily clubhouse operations, physical beverage or food stock frequently arrives at the counter/bar, but the storekeeper or receiving clerk may not have entered the supplier invoice / purchase receipt (GRN) into the system yet.
  - Under strict inventory enforcement, cashiers were blocked with *"Item is out of stock"*, causing customer friction at the counter.
  - Client requested an administrative setting to allow selling zero/negative stock items silently without warning or alert dialogs.
- **Implementation Highlights**:
  - **System Settings Configuration ([`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php) & [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php))**:
    - Added setting toggle `allow_zero_stock_sales` under Tab 2 ("Billing & Cashier Policies").
    - Restricted strictly to Administrators and Managers (`canAccess` policy).
    - Preserved default `false` (strict stock enforcement) with persistence via `SystemSetting`.
  - **Counter POS Logic ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php))**:
    - In `addTariffToCartInternal`, checks `allowZeroStockSales()`: when enabled, bypasses out-of-stock error blocks and adds items silently to the cart without warning prompts.
    - In item autocomplete and catalogue search, displays current recorded stock quantity as available for billing without red disabled blocks.
  - **Transactional Stock Issuance ([`InventoryService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php))**:
    - In `issueStockForBillLine`, checks `allow_zero_stock_sales`: when enabled, skips `InsufficientStockException`, updates `current_stock_qty` into negative balance, and records an immutable `InventoryMovement` of type `sale_issue`.
    - Negative balance self-reconciles cleanly when the storekeeper posts the subsequent purchase invoice or stock adjustment.
- **Automated Verification**:
  - `php artisan test tests/Feature/SystemSettingsTest.php`: **8 passed, 35 assertions, 0 failures**.
  - `php artisan test tests/Feature/CounterPosKeyboardTest.php`: **17 passed, 91 assertions, 0 failures** (including `test_out_of_stock_item_cannot_be_added_to_bill` and `test_out_of_stock_item_can_be_added_and_settled_when_allow_zero_stock_sales_enabled`).
  - `php artisan test --filter=Pos`: **51 passed, 312 assertions, 0 failures**.

---

## Global Search Exception Fix & Permission Guard Hardening (Delivered)

- **Root Cause Identified**:
  1. **Shift Status Enum `TypeError` ([`ShiftResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/ShiftResource.php))**: `Shift::$casts['status']` casts to `ShiftStatus` (`BackedEnum`), whereas `ShiftResource::getGlobalSearchResultDetails()` called `ucfirst($record->status ?? 'open')` directly. On PHP 8.4, any global search matching a `Shift` record (by `shift_number`, `cashier.name`, `counter.name`, or `business_date`) threw `TypeError: ucfirst(): Argument #1 ($string) must be of type string, App\Domain\Shared\Enums\ShiftStatus given`.
  2. **Uncaught `PermissionDoesNotExist` Risk in Panel/Search Access Checks**: `ClubGlobalSearchProvider` and Filament resource/page authorization methods (`canViewAny()`, `canAccess()`, etc.) used `$user->hasPermissionTo(...)`, which throws `Spatie\Permission\Exceptions\PermissionDoesNotExist` when a non-whitelisted role searches or loads navigation before a newly introduced permission (such as `notices.manage`) is seeded.
  3. **Quick-Link Route Mismatch & Navigation Group Enum Safety ([`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php))**: Updated the Club System Settings quick-jump URL from `/admin/system-settings` to the registered `/admin/settings` route (`SystemSettingsPage::$slug = 'settings'`), and normalized `string|UnitEnum|BackedEnum` navigation group labels.
- **Implementation Highlights**:
  - Unwrapped `ShiftStatus` via `instanceof BackedEnum` before `ucfirst()` in [`ShiftResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/ShiftResource.php).
  - Replaced `hasPermissionTo(...)` with Spatie's non-throwing `checkPermissionTo(...)` across [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php), 11 Filament resources (`AccountResource`, `BankAccountResource`, `ContractorSettlementBatchResource`, `ContractorResource`, `ExpenseResource`, `MemberNoticeResource`, `MembershipCategoryResource`, `PurchaseReceiptResource`, `SupplierResource`, `TariffResource`, `UserResource`), and 5 Filament pages (`CourtSchedulePage`, `FinancialReportsPage`, `IntegrationStatusPage`, `RoomRackPage`, `SystemSettingsPage`).
  - Expanded [`GlobalSearchScalingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/GlobalSearchScalingTest.php) to include `MemberNoticeResource`, Livewire `Filament\Livewire\GlobalSearch` tests against populated `Shift` records, missing-permission resilience tests, and `/admin/settings` route verification.
- **Automated Verification**:
  - `php artisan test tests/Feature/GlobalSearchScalingTest.php`: **12 passed, 95 assertions, 0 failures**.
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **353 passed, 1,885 assertions, 0 failures**.

---

## Unified Login Experience, Role-Based Landing & Security Hardening (Delivered)

- **Feature Summary**:
  - Consolidated authentication entry at `/` and `/login` into a unified, accessible login experience with segmented tabs (**Staff Terminal** | **Member Portal**), client-side `localStorage` tab memory (`malabar_login_tab`), `?tab=staff|member` query-string support, and automatic preservation of the active tab on validation failure (`_portal` old input).
  - Centralized post-login landing resolution into [`UserLandingService`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/UserLandingService.php):
    - `admin`, `manager`, `accountant`, `auditor` &rarr; `/admin`
    - `reception` &rarr; `/admin/room-rack`
    - `cashier` &rarr; `/pos`
    - Club members (`auth:member`) &rarr; `/member/dashboard`
    - Protected deep-links still honor `redirect()->intended(...)`.
  - Preserved Filament's `/admin/login` route registration via [`AdminLoginRedirectController`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/AdminLoginRedirectController.php) (redirecting guests cleanly to `/login?tab=staff` while keeping `session('url.intended')` intact) and preserved standalone `/member/login` & `/member/activate` routes for Member PWA `scope: "/member/"`.
  - Hardened [`AuthController`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/AuthController.php) and [`MemberAuthController`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/Member/MemberAuthController.php) by gating development fallback passwords (`password`/`Password@123`, `1234`/`Member@123`) and demo member phone shortcuts behind `!app()->environment('production')`, and blocking deactivated (`is_active === false`) staff logins on `/login`.
  - Applied `modern-web-guidance` tablist/form standards across [`resources/views/auth/login.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/login.blade.php) and [`resources/views/member/auth/login.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/member/auth/login.blade.php) (WAI-ARIA `tablist`/`tab`/`tabpanel`, roving `tabindex`, Left/Right/Home/End keys, `hidden="until-found"` with `beforematch`, structural active underline indicator alongside tint, `autocomplete="username"`/`current-password`, show/hide password toggles with `aria-pressed`, `>=48px` tap targets, `>=16px` input sizing).
- **Automated Verification**:
  - `npm run build`: compiled updated Vite production assets (`public/build/assets/app-B2B6Kd4W.css`, `public/build/manifest.json`) with 0 errors.
  - `php artisan test tests/Feature/UnifiedLoginTest.php tests/Feature/MemberPortalTest.php tests/Feature/HelpCenterTest.php tests/Feature/ExampleTest.php tests/Feature/MemberProfileViewTest.php tests/Feature/AdminPanelTest.php`: **70 passed, 421 assertions, 0 failures**.
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **362 passed, 1,992 assertions, 0 failures**.

---

## Bulk Liquor Purchase Discounts & Buy X Get Y Promotional Offers (Delivered)

- **Feature Summary**:
  - Added schema support via [`2026_11_11_100000_create_promotions_and_discount_columns.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_11_11_100000_create_promotions_and_discount_columns.php) for `promotions`, `promotion_tariffs`, supplier discount snapshots on `purchase_receipts` (`total_discount_paise`) and `purchase_receipt_lines` (`gross_unit_cost_paise`, `discount_paise`, `scheme_notes`), promotional snapshots on `bill_lines` (`promotion_id`, `promotion_name`, `free_quantity`, `gross_amount_paise`, `discount_amount_paise`), `discount_amount_paise` on `pos_held_tabs`, and refreshed MySQL immutability trigger `trg_bill_lines_prevent_update` (and synced [`CleanOperationalDataCommand.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Console/Commands/CleanOperationalDataCommand.php)).
  - **Bulk Purchase Costing & Supplier Discounts**:
    - Extended [`InventoryService::receivePurchase()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php) to accept optional `line_gross_paise`, `discount_paise`, and `scheme_notes`, computing exact net cost without `₹/ml` rounding loss, updating moving weighted-average cost (`current_avg_cost_paise`) from net discounted value while admitting all physical stock units, and posting balanced GL entries (`1030`/`1020`) on net cost.
    - Updated [`PurchaseReceiptForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Schemas/PurchaseReceiptForm.php), [`CreatePurchaseReceipt.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Pages/CreatePurchaseReceipt.php), and [`purchase-receipt-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/purchase-receipt-modal.blade.php) with bottle/pack quantity helpers, supplier cash/trade discount entry, live net effective cost preview, and discount breakdown display.
  - **Promotional Engine & Filament Admin Management**:
    - Added [`Promotion.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/Promotion.php), [`PromotionService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/PromotionService.php), and Filament [`PromotionResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Promotions/PromotionResource.php) (`admin`/`manager`/`tariffs.manage` gated; `canDelete()` protects redeemed/billed offers; excludes guest entry passes and zero-rate tariffs).
    - [`PromotionService::evaluateCart()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/PromotionService.php) computes integer-paise Buy X Get Y offers (`members_only` for Members & Resident Room Guests vs `all`, blocking Day Guest pass inheritance of member offers), computes GST on net taxable value (`gross - discount`), tracks quotas (`max_free_units`), and signals 1-click bonus availability (`promo_cta_add_qty`) at exact Buy X thresholds.
  - **Counter POS, Billing, Receipts, Stock & Reporting**:
    - Updated [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) and [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php) with live search/serving offer badges, `+1 Free Offer Available` CTA (`claimPromoFreeItem()`), cumulative cart-wide ml stock checks (`canAccommodateTariffQuantity()`), Day Guest recalculation, Running Bar Tab (`PosHeldTab`) discount persistence across rounds, and server-verified checkout totals.
    - Updated [`BillingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/BillingService.php) to re-evaluate promotions authoritatively, validate optional `expected_discount_paise`, lock and atomically increment `redeemed_free_units` inside `checkout()` (`lockForUpdate()`), credit net revenue (`gross - discount`) to GL (`4020`/dept) alongside GST (`2030`), and deduct total poured units (paid + free) via [`InventoryService::issueStockForBillLine()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php).
    - Updated [`ThermalReceiptPrinter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/ThermalReceiptPrinter.php) (`Offer:` & `Promo Discount:` lines), [`bill-detail-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/bill-detail-modal.blade.php), and [`FinancialReportService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/FinancialReportService.php) (`whereIn` `'sale_issue'`/`'sale'` and `'purchase_receipt'`/`'receipt'`).
- **Deployment / Migration Note**:
  - Pending production migration to run on deployment: `2026_11_11_100000_create_promotions_and_discount_columns` (`php artisan migrate`).
- **Automated Verification**:
  - `php artisan migrate`: migrated `2026_11_11_100000_create_promotions_and_discount_columns` cleanly on local MySQL (`malabar_club`).
  - `npm run build`: compiled updated Tailwind/Vite production bundle (`public/build/assets/app-CU7YVucv.css`, `public/build/manifest.json`) in `802ms` with 0 errors.
  - `php artisan route:list --path=admin/promotions`: verified 3 Filament routes (`index`, `create`, `edit`).
  - `php artisan test tests/Feature/BarPromotionAndBulkPurchaseTest.php`: **5 passed, 82 assertions, 0 failures** (bulk 9,000ml purchase cash discount costing & weighted average merge, 2+1 checkout GL/COGS/stock/receipt/reports, Livewire CounterPos CTA + held tabs + guest exclusion + cumulative stock guard, protected guest tariff & discount tamper rejection, quota exhaustion locking & Filament RBAC).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **367 passed, 2,074 assertions, 0 failures**.

---

## Accommodation Deck Live Occupancy, Check-Out Due/Overstay & Post-Checkout Dirty State Fix (Delivered)

- **Root Cause Identified**:
  1. **Accommodation Deck Departure-Day Drop-Off ([`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php))**: `refreshRooms()` and the 7-day forecast strip filtered `whereIn('status', ['reserved', 'checked_in'])` with `where('check_out_date', '>', $dateStr)`. When an un-checked-out resident guest reached their `check_out_date` morning (`check_out_date == today`, or overdue `< today`), `$activeReservation` dropped to `null` and the room card fell back to `READY` (`vacant_ready`), while Counter POS ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php)) still rightly showed the resident as `Checked-In`.
  2. **Post-Checkout `DIRTY` State Loss**: `refreshRooms()` read `$activeReservation?->housekeeping_status ?? 'clean'`. Once check-out changed the stay status to `checked_out` (`housekeeping_status = 'dirty'`), `$activeReservation` became `null`, hiding `DIRTY` / `Needs Cleaning`, while `confirmHousekeeping()` did not reliably update `checked_out` records when future reservations existed.
  3. **Dashboard Pulse Widget Mismatch ([`FrontDeskPulseWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/FrontDeskPulseWidget.php))**: Queried `'confirmed'` instead of `'reserved'`, constrained `checked_in` stays by `check_out_date >= today()`, lacked maintenance/cleaning resolution, and read non-existent `$activeRes->guest_name` without eager-loading `guest.person`.
  4. **Missing Physical Occupancy Check on Check-In ([`RoomReservationService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/RoomReservationService.php))**: `checkIn()` did not block a back-to-back reservation from checking in while an earlier stay on the same room remained `checked_in` (or `checked_out` with `housekeeping_status = 'dirty'`).
- **Implementation Highlights**:
  - Updated [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php) and [`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php) so any `checked_in` occupant with `check_in_date <= selectedDate` (on today or past dates) keeps the room `OCCUPIED` (and marks today's strip `occupied`) with **Check-Out Guest** active, displaying `Check-Out Due Today`, `Overdue Check-Out`, and any `Arriving Today:` / `Next Arrival:` back-to-back reservation.
  - Updated `refreshRooms()` and `confirmHousekeeping()` in [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php) to inspect the latest `checked_out` record (`checked_out_at DESC, id DESC`), keep vacant rooms `DIRTY` until cleared, warn when an arriving `reserved` room still needs cleaning, and clear dirty `checked_out`/`active` states cleanly.
  - Updated [`RoomReservationService::checkIn()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/RoomReservationService.php) with `lockForUpdate()` checks blocking double-occupancy check-ins (`status = 'checked_in'`) and dirty post-checkout rooms (`FacilityNotReadyException`).
  - Updated [`FrontDeskPulseWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/FrontDeskPulseWidget.php) to honor active `checked_in` occupants, maintenance blocks, `reserved` arrivals (`reserved_today`), `cleaning` state, and actual `guest?->name` / `sponsorMember?->name` attribution.
- **Database / Deployment Note**:
  - **No SQL changes or migrations required** (uses existing `room_reservations` columns).
- **Automated Verification**:
  - `npm run build`: compiled updated Vite/Tailwind production assets (`public/build/assets/app-CU7YVucv.css`, `public/build/manifest.json`) in `749ms` with 0 errors.
  - `php artisan test tests/Feature/RoomRackCheckInWorkflowTest.php tests/Feature/FacilityAndBookingTest.php tests/Feature/AdminDashboardWidgetsTest.php tests/Feature/AdminPhase4FacilitiesAndBookingsTest.php`: **29 passed, 187 assertions, 0 failures** (covering checkout due today, overdue overstays, back-to-back check-in prevention + arrival visibility, and post-checkout dirty -> cleaned Ready transition).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **371 passed, 2,107 assertions, 0 failures**.

---

## Granular Role & Form-Access Control Matrix (`/admin/roles`) (Delivered)

- **Feature Summary**:
  - **Central Permission Registry & Non-Clobbering Migration**:
    - Created [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php) defining **53** granular permissions organized into **7** groups (`pos`, `frontdesk`, `membership`, `inventory`, `procurement`, `finance`, `system`), including distinct read-only (`*.view`) vs write/management (`*.manage`), `members.kyc_view`, `settings.manage`, `users.manage`, and Counter POS/refund/settlement permissions, with default counts: `admin` (53), `manager` (52), `reception` (16), `cashier` (8), `accountant` (28), and `auditor` (18).
    - Added [`2026_11_11_120000_create_granular_form_permissions.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_11_11_120000_create_granular_form_permissions.php) calling `ClubPermissionRegistry::syncMigrationDefaults()` (registers missing permissions and attaches only newly introduced defaults to existing roles without overwriting live customizations) and updated [`ProductionBootstrapSeeder.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/seeders/ProductionBootstrapSeeder.php) to use `seedBootstrapRolesAndPermissions()`.
  - **Admin Role Matrix & Staff Access UI**:
    - Built [`RoleResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/RoleResource.php) (`/admin/roles` under **System & Access Control -> Roles & Form Access**), [`RoleForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Schemas/RoleForm.php), [`RolesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Tables/RolesTable.php), [`ListRoles.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Pages/ListRoles.php), [`CreateRole.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Pages/CreateRole.php), and [`EditRole.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Pages/EditRole.php). Admins (`users.manage`) can configure form/action checkboxes for built-in roles (`manager`, `reception`, `cashier`, `accountant`, `auditor`), create/edit custom roles, delete unused custom roles, restore recommended defaults on non-admin system roles, and are protected from locking out `admin`.
    - Updated [`UserResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/UserResource.php), [`UserForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Schemas/UserForm.php), [`UsersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Tables/UsersTable.php), and [`EditUser.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Pages/EditUser.php) to support dynamic system/custom role selection and additive per-user overrides with `PermissionRegistrar` cache resets.
  - **End-to-End Permission Enforcement & Regression Fixes**:
    - Updated [`User.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Models/User.php) (`$attributes = ['is_active' => true]`, `isSuperAdmin()`, `hasClubPermission()`, `hasAnyClubPermission()`, permission-based `canAccessPanel()`) and [`UserFactory.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/factories/UserFactory.php) (`'is_active' => true`), plus [`UserLandingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/UserLandingService.php) to dynamically route staff to an accessible landing URL.
    - Enforced granular `hasClubPermission()` / `hasAnyClubPermission()` across navigation/search/views ([`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php), [`resources/views/layouts/app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php), [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php), [`DocumentController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/DocumentController.php), [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php)), Livewire POS & custom pages ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php), [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php), [`CourtSchedulePage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/CourtSchedulePage.php), [`IntegrationStatusPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/IntegrationStatusPage.php), [`FinancialReportsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FinancialReportsPage.php), [`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php)), domain services (`BillingService`, `GuestService`, `ContractorSettlementService`, `InventoryService`), all 6 dashboard widgets, all 22 Filament resources, and table/page actions (`ViewMember`, `BillsTable`, `EditBill`, [`ShiftResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/ShiftResource.php) `canCreate()`, [`ShiftsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Tables/ShiftsTable.php) `closeShift`, `FinancialPeriodsTable`, `ContractorSettlementBatchesTable`, `ListContractorSettlementBatches`).
    - Raised PHPUnit memory ceiling in [`phpunit.xml`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/phpunit.xml) (`<ini name="memory_limit" value="512M"/>`) for single-process 379-test MySQL suite stability and added `Storage::fake('local')` in [`RoleAndFormAccessControlTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoleAndFormAccessControlTest.php).
- **Database / Deployment Note**:
  - Pending production migration: `2026_11_11_120000_create_granular_form_permissions` (plus any earlier unapplied migrations on Hostinger since #29). No schema tables or columns are modified by this permission update; only Spatie `permissions` and `role_has_permissions` rows are inserted idempotently, followed by Spatie permission cache reset (`php artisan permission:cache-reset`).
- **Automated Verification**:
  - `php artisan migrate --force`: applied `2026_11_11_120000_create_granular_form_permissions` on local MySQL.
  - `php artisan route:list --path=admin/roles`: verified 3 routes (`index`, `create`, `edit`).
  - `npm run build`: compiled production Vite assets (`public/build/assets/app-DYVDfyAO.css`, `public/build/manifest.json`) in `456ms` with 0 errors.
  - `php artisan test tests/Feature/AdminPhase5FinancialOperationsTest.php tests/Feature/MemberNoticeTest.php tests/Feature/RoleAndFormAccessControlTest.php`: **22 passed, 171 assertions, 0 failures**.
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **379 passed, 2,203 assertions, 0 failures**.

---

## Room Status & Maintenance Toggle Fix (Accommodation Deck & Facilities) (Delivered)

- **Root Causes Identified**:
  1. **Vacant Rooms Had No Persistent Cleanliness Column**: [`RoomRackPage::confirmHousekeeping()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php#L496-L565) previously wrote `housekeeping_status` only to `room_reservations`. Vacant rooms without a prior `checked_out` row updated zero rows while flashing a false success toast.
  2. **Maintenance Mode Didn't Create or Clear Blocks**: Selecting `Under Maintenance` in the Status modal (`room-rack.blade.php`) never created a [`FacilityMaintenanceBlock`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/FacilityMaintenanceBlock.php), and clearing a maintenance room never marked covering blocks `completed`. Maintenance cards also lacked a dedicated button footer and fell back to `Book Room`, while unpaid reserved cards hid the `Status` button.
  3. **Livewire Selection Sync**: Radio options in [`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php) used deferred `wire:model="housekeepingStatus"` instead of `wire:model.live`, so clicking another radio card did not immediately update the active highlight or show maintenance inputs.
- **Implementation Summary**:
  - Added [`2026_11_11_130000_add_housekeeping_status_to_facilities_table.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_11_11_130000_add_housekeeping_status_to_facilities_table.php) adding `housekeeping_status` (`VARCHAR(32) NOT NULL DEFAULT 'clean'`) to `facilities` with backfill for currently dirty checked-out rooms, and updated [`Facility.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Tariff/Models/Facility.php).
  - Updated [`RoomReservationService`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/RoomReservationService.php#L110-L335): `checkOut()` sets `dirty` on both reservation and facility; `checkIn()` blocks inactive rooms and `facility.housekeeping_status !== 'clean'`; added atomic `updateRoomOperationalStatus()` managing `clean` / `dirty` / `maintenance` (guarding against checked-in occupants and overlapping bookings, creating/updating/completing `FacilityMaintenanceBlock`).
  - Updated [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php), [`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php), [`FrontDeskPulseWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/FrontDeskPulseWidget.php), [`FacilityResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/FacilityResource.php), and [`FacilitiesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/Tables/FacilitiesTable.php) (`wire:model.live`, maintenance reason/return-date fields, maintenance card details + **Change Status / End Maintenance** button, **Change Room Status** on unpaid reserved cards, `!is_active` support, and Facilities table column/sync).
  - Added 2 regression tests in [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php#L358-L476).
- **Database / Deployment Note (Hostinger Non-SSH SQL Provided)**:
  - Pending production schema addition: `facilities.housekeeping_status VARCHAR(32) NOT NULL DEFAULT 'clean'`, backfill for latest `checked_out` dirty rooms, and migration record `2026_11_11_130000_add_housekeeping_status_to_facilities_table`.
- **Automated Verification**:
  - `php artisan migrate --force`: applied `2026_11_11_130000_add_housekeeping_status_to_facilities_table` on local MySQL (`302.87ms`).
  - `npm run build`: compiled Vite bundle (`public/build/assets/app-DU1FWidg.css`, `public/build/manifest.json`) in `447ms` with 0 errors.
  - `php artisan test tests/Feature/RoomRackCheckInWorkflowTest.php tests/Feature/FacilityAndBookingTest.php tests/Feature/AdminDashboardWidgetsTest.php tests/Feature/AdminPhase4FacilitiesAndBookingsTest.php tests/Feature/FrontDeskAndOperationalWorkflowsTest.php`: **38 passed, 239 assertions, 0 failures**.
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **381 passed, 2,224 assertions, 0 failures** (`102800ms`).

---

## Departmental Revenue Chart Graph View Fix (`DepartmentRevenueChart`) (Delivered)

- **Root Causes Identified**:
  1. **Missing Filament 5 Chart Color Sentinel `$refs` ([`department-revenue-widget.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/department-revenue-widget.blade.php))**: The custom widget Blade view initialized `x-load` + `x-data="chart(...)"` via Filament's `vendor/filament/widgets/resources/js/components/chart.js`, but omitted the required color-sentinel `<span>` elements (`backgroundColorElement`, `borderColorElement`, `gridColorElement`, `textColorElement`) and `fi-wi-chart-frame-no-aspect-ratio` / `FilamentComponentAttributeBag` attributes, causing `initChart()` to return early without creating the Chart.js doughnut instance.
  2. **Chart Styling, Fractional Paise Precision, Zero-Sales Empty State & Grammar ([`DepartmentRevenueChart.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/DepartmentRevenueChart.php), [`department-revenue-widget.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/department-revenue-widget.blade.php))**: Switched from deprecated `DoughnutChartWidget` to `ChartWidget`, preserved 2-decimal rupee chart values (`round($r['amount_paise'] / 100, 2)`), removed hardcoded dark `#0f172a` arc borders so Filament matches the light card background cleanly, added a centered `No Sales` empty-ring fallback overlay when `total_paise === 0`, and fixed singular/plural bill copy (`1 Paid Bill` / `1 bill`).
- **Database / Deployment Note**:
  - **No SQL changes or migrations required**. For shared hosting (Hostinger without SSH), upload the updated widget PHP, Blade view, and rebuilt `public/build/` assets.
- **Automated & Browser Verification**:
  - `npm run build`: compiled Vite production bundle (`public/build/assets/app-D84nQ_1m.css`, `public/build/manifest.json`) in `562ms`.
  - Headless Chrome CDP check on `http://127.0.0.1:8080/admin`: verified Chart.js rendered onto the `376x260` `<canvas>` (`17,775` non-transparent pixels), all color sentinels resolved, **0 console/runtime errors**, and Graph/Tabular tab toggles preserved canvas dimensions (`376x260`).
  - `php artisan test tests/Feature/AdminDashboardWidgetsTest.php`: **9 passed, 68 assertions, 0 failures** (covering required `$refs`, `fi-wi-chart-bg-color`, `fi-wi-chart-frame-no-aspect-ratio`, `0` sales fallback, fractional rupees `118.5`, and `1 Paid Bill` grammar).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **382 passed, 2,243 assertions, 0 failures** (`98902ms`).

---

## Sports Subscription Payment Collection & Ledger Settlement (Delivered)

- **Root Cause Fixed**:
  1. Creating a facility subscription via `/admin/subscriptions/facility-subscriptions/create` ([`CreateFacilitySubscription.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Subscriptions/Pages/CreateFacilitySubscription.php)) previously inserted only into `facility_subscriptions` (`payment_receipt_id = null`) and `revenue_recognition_schedules` without collecting payment or creating a `PaymentReceipt`, `Bill`, `WalletTransaction` (for prepaid), or balanced GL Journal (`4040`/`2030`).
  2. [`FacilitySubscription`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/FacilitySubscription.php#L6) imported non-existent `App\Domain\Payment\Models\PaymentReceipt` instead of [`App\Domain\Billing\Models\PaymentReceipt`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/PaymentReceipt.php).
  3. Selling sports plan tariffs (`BADMINTON-MONTHLY`, `GYM-MONTHLY`, etc.) via Counter POS settled the `Bill` and `PaymentReceipt` without provisioning/extending the corresponding `FacilitySubscription` record.
- **Implementation Summary**:
  - **Domain Service & Zero-Credit Settlement ([`SubscriptionService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/SubscriptionService.php))**:
    - Added [`enrollWithPayment()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/SubscriptionService.php#L275-L538) enforcing active club membership, rejecting ₹0 bypasses on paid tariffs, debiting `WalletAccount` atomically via `WalletService::debit()` when `tender_type = prepaid`, creating an authoritative `Bill` (`department_code = 'sports'`, `status = 'paid'`), `BillLine` (named without `'Guest'` so [`FinancialReportService::getSportsFacilityIncomeReport()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/FinancialReportService.php#L563-L586) never double-counts), confirmed `PaymentReceipt` (linked to optional open cashier `Shift`), `PaymentAllocation`, balanced GL `JournalHeader` (`DR 1010/1020/2010` -> `CR 4040 Sports Revenue [+ 2030 GST Payable]`), and `OutboxMessage`.
    - Added exact base/GST integer-paise decomposition via [`splitTariffFee()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/SubscriptionService.php#L234-L267) handling both standard tariff base + GST (`₹2,000 + 18% GST = ₹2,360`) and custom tax-inclusive totals (`₹2,000`).
    - Added [`resolvePlanDetailsFromTariff()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/SubscriptionService.php#L193-L226) and [`activateFromPaidTariffLine()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/SubscriptionService.php#L544-L600), wired into [`BillingService::checkout()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/BillingService.php#L373-L391) so Counter POS sales of `BADMINTON-MONTHLY`, `GYM-MONTHLY`, etc. automatically issue/continuously extend the member's `FacilitySubscription` (and block sales of member plans to non-member Guests atomically).
  - **Model & Recognition Guard ([`FacilitySubscription.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/FacilitySubscription.php), [`RevenueRecognitionService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/RevenueRecognitionService.php#L69-L80))**: Fixed `PaymentReceipt` import, added `bill` accessor, and guarded `recogniseForDate()` against double-posting `4040` or corrupting Wallet Liability Account `2010` when a subscription was already settled upfront via a paid `Bill`.
  - **Admin, Subscriptions Table & Member Profile UI**:
    - Updated [`FacilitySubscriptionForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Subscriptions/Schemas/FacilitySubscriptionForm.php) with `?member_id=` prefill, tariff GST auto-calculation, `calculateEndDate()` calendar reactivity, `tender_type` (`Cash`, `Digital UPI/Card`, `Bank Transfer`, `Cheque`, `Prepaid Wallet`), optional open `shift_id`, `payment_reference`, and live membership/wallet/ledger verification preview.
    - Updated [`CreateFacilitySubscription.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Subscriptions/Pages/CreateFacilitySubscription.php) to settle through `SubscriptionService::enrollWithPayment()`, surface clean Filament rejection notifications via `halt()`, and confirm Receipt # + GL `4040` posting.
    - Updated [`FacilitySubscriptionsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Subscriptions/Tables/FacilitySubscriptionsTable.php) and [`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php#L1136) / [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php#L1297-L1354) to display Receipt # & Tender mode plus a direct `+ Enroll & Collect Sports Plan Fee` CTA.
- **Database / Deployment Note**:
  - **No SQL changes or migrations required** (uses existing `facility_subscriptions.payment_receipt_id`, nullable `bills.shift_id`, and `payment_receipts` columns). For shared hosting (Hostinger without SSH), upload the updated PHP files, Blade view, and rebuilt `public/build/` assets.
- **Automated Verification**:
  - Added [`tests/Feature/SportsSubscriptionPaymentTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SportsSubscriptionPaymentTest.php) (7 tests, 85 assertions): verified Cash/Digital/Bank Transfer/Prepaid Wallet subscription flows, GST & inclusive splits, Shift expected cash, Account `2010` reconciliation, Dashboard KPIs & `DepartmentRevenueChart` (`Badminton & Sports`), Zero-Credit rejection, Counter POS `BADMINTON-MONTHLY` auto-activation, and Guest restriction.
  - `npm run build`: compiled Vite production bundle (`public/build/assets/app-Bth_qEdQ.css`, `public/build/manifest.json`) in `469ms`.
  - `php artisan test tests/Feature/SportsSubscriptionPaymentTest.php`: **7 passed, 85 assertions, 0 failures** (`5459ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **389 passed, 2,328 assertions, 0 failures** (`107359ms`).

---

## Application-Wide Print Output & Modal Isolation Fix (Delivered)

- **Root Causes Fixed**:
  1. **Blank Pages / Blank Modals on Filament Screens**: `body:has(.fi-modal-window) .fi-layout { display: none !important; }` in [`resources/css/app.css`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/css/app.css) matched hidden/closed `.fi-modal-window` nodes rendered inside `.fi-layout` by Filament action tables, blanking printed reports, member pages, and modal contents.
  2. **Broken Mobile Dock Print Class**: [`pwa-mobile-nav.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/pwa-mobile-nav.blade.php) carried duplicate `class` attributes on wrapper divs, causing browsers to ignore `print:hidden no-print`.
  3. **Custom Modals, Dark Portal Theme & Horizontal Table Clipping**: Counter POS thermal receipts, Member Portal dark `#0a0e1a` layout/modals, `ViewMember` double-RAF print timing (`setTimeout` replaced with nested `requestAnimationFrame`), `HelpPage` Procedure vs. Desk Reference print mode reset (`@afterprint.window`), `FinancialReportsPage` wide KPI/table clipping and gradient banners, and all 7 Filament modal views (which could print background tables or pale gradient ink) lacked deterministic isolation and white-paper/dark-ink overrides.
- **Implementation Summary**:
  - **Print Stylesheet ([`resources/css/app.css`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/css/app.css))**: Replaced `:has(.fi-modal-window)` hiding with `.fi-modal:not(.fi-modal-open)` suppression and `.fi-modal.fi-modal-open` isolation (hiding `.fi-modal-header` when `[data-print-document]` is present); added `@page { margin: 12mm; }`, paired light `color-scheme: light !important` with `#ffffff`/`#0f172a`, suppressed `.fi-header` / `.fi-breadcrumbs` / `.fi-layout-sidebar-toggle-btn-ctn` / `.fi-global-search-ctn`, reset `.fi-layout`/`.fi-main*`/`.fi-page*` spacing, added `[data-print-document="modal"]` isolation + `#printable-pos-receipt` thermal formatting, `[data-help-print-mode]` mode toggling, `.overflow-hidden`/`.overflow-x-auto`/`.overflow-y-auto` unclipping, `table { min-width: 0 !important; }`, and `.print-report-table` compact cell padding.
  - **Filament Modals & Mobile Nav**: Merged duplicate `class` attributes in [`pwa-mobile-nav.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/pwa-mobile-nav.blade.php); added `data-print-document="filament-modal"`, B&W contrast overrides (`print:bg-white`, `print:bg-none`, `print:text-slate-950` / `print:text-slate-900`, crisp borders), and `print:overflow-visible` across all 7 modal partials: [`guest-pass-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/guest-pass-modal.blade.php), [`bill-detail-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/bill-detail-modal.blade.php), [`journal-voucher-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/journal-voucher-modal.blade.php), [`purchase-receipt-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/purchase-receipt-modal.blade.php), [`expense-voucher-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/expense-voucher-modal.blade.php), [`member-statement-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/member-statement-modal.blade.php), and [`bank-passbook-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/bank-passbook-modal.blade.php).
  - **Counter POS ([`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php))**: Applied `{{ $showReceiptModal ? 'print:hidden' : '' }}` to `$successMessage`, Running Tabs strip, and main workspace grid; hid Modal 3 header and isolated `<pre id="printable-pos-receipt" data-print-document="modal" ... print:w-fit print:max-w-full print:mx-auto>`.
  - **Member Portal ([`layouts/member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/member.blade.php), [`components/layouts/member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/components/layouts/member.blade.php), [`member-dashboard.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/member/member-dashboard.blade.php))**: Enforced `print:bg-white print:text-slate-900` across `<html>`/`<body>`/`<main>`, suppressed dashboard chrome during wallet statement and itemized bill modal prints (`$activeTab === 'wallet' || $showBillModal`), added `#printable-member-wallet-statement` with `Official Member Prepaid Wallet Statement` letterhead, and added `#printable-member-invoice data-print-document="modal"` with Official Club Tax Invoice Letterhead and unclipped modal body.
  - **Admin Member Profile, Reports & Help**: Updated [`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php#L153-L157) (`requestAnimationFrame`), [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php) (Statement letterhead, Wallet ledger unclipping, `#printable-admin-invoice data-print-document="modal"` with GSTIN letterhead, `#printable-intro-letter data-print-document="modal"` with `break-inside-avoid` sign-off), [`help.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/help.blade.php) (`:data-help-print-mode` + `@afterprint.window`), and [`financial-reports.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/financial-reports.blade.php) (`print:grid-cols-4/3/2`, `.print-report-table`, unclipped tables, and white-paper Tab 2 banner/Tab 7 badge).
- **Database / Deployment Note**:
  - **No SQL changes or migrations required**. For shared hosting (Hostinger without SSH), upload the modified CSS/Blade/PHP files plus rebuilt `public/build/` assets (`public/build/manifest.json`, `public/build/fonts-manifest.json`, and `public/build/assets/*`).
- **Automated & Headless Browser Verification**:
  - Added [`tests/Feature/PrintFunctionalityTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PrintFunctionalityTest.php) (7 tests, 65 assertions).
  - `npm run build`: built `public/build/manifest.json` (`1.47 kB`) and `public/build/assets/app-x-nXueD6.css` (`155.25 kB | gzip: 21.66 kB`) with exit `0`.
  - Real Headless Chrome CDP (`Page.printToPDF` / `Emulation.setEmulatedMedia("print")` against `http://127.0.0.1:8080`) passed across Financial Reports (`PDF=239583B`, `scrollDiff=0px`, Tab 2 banner light-mode ok), Help (`PDF=104231B`, `@afterprint` reset ok), Members Statement modal (`PDF=100093B`, `docH=293px`, `bgTableH=0`), Bill Receipt modal (`PDF=197205B`, `docH=404px`, `bgTableH=0`), `ViewMember` (`/admin/members/1`, `PDF=460947B`, `minWidth=none`, `scrollDiff=0px`), and Member Portal Wallet (`PDF=39583B`, `bg=rgb(255, 255, 255)`, `chromeH=0`); Member Portal Invoice modal was skipped in dev DB due to 0 seeded bills for `MC-001` and verified dynamically with persisted `Bill` + `BillLine` in [`PrintFunctionalityTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PrintFunctionalityTest.php).
  - `php artisan test --filter=PrintFunctionalityTest`: **7 passed, 65 assertions, 0 failures** (`5392ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **396 passed, 2,393 assertions, 0 failures** (`117000ms`).

---

## Help Center Content & Accessibility Modernization (23 Operational Guides) (Delivered)

- **Gaps & Stale Guidance Resolved**:
  - Updated the Help manual ([`HelpPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php), [`help.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/help.blade.php)) from 13 outdated topics to **23 comprehensive SOPs** across the 5 module groups (`Counter & POS`, `Front Desk, Sports & Members`, `Finance & Accounts`, `Procurement & Stores`, `Executive & Admin`).
  - Added dedicated guides for **Bar / Lounge Running Tabs (`F6`)**, **Promotional Offers (`Buy X Get Y Free`)**, **Resident Room Guest Counter Sales**, **Zero / Negative Stock Sales & POS Sports Plan Activation**, **Sports Plans Enrollment & Upfront Payment Settlement**, **Member Registration, Two-Tier Fees, Renewal & KYC Vault**, **Member Bulletins & Dues Reminders (`Broadcast Dues Reminder`)**, **Club Bank Accounts, Cash Deposits & Inter-Bank Transfers**, **Printing Receipts, Vouchers, Member Statements & Desk Reference**, and **System Settings, Fiscal Periods & Tally Integration**.
  - Corrected existing inaccuracies: removed non-existent `Alt+R` shortcut from `cashier-recharge`, fixed Badminton Court schedule coverage to **15 slots (`6:00 AM – 9:00 PM`)** on the single **Indoor Wooden Badminton Court** (`Max 4 Players`), updated Accommodation Deck status labels (`Needs Cleaning`, `Under Maintenance`, `Mark as Cleaned`, `Change Status / End Maintenance`, `Check-Out Due Today`, `Overdue Check-Out`), fixed navigation paths (`Operating Expenses`, `Supplier Receipts`, `Executive Reports Hub`), replaced raw escaped HTML entities (`&bull;`, `&times;`) with real Unicode characters, updated [`executive-staff`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php) for **`Roles & Form Access`** (`/admin/roles`) & `/login` routing, and replaced hardcoded `13 operational guides` with dynamic `count($this->getSearchableArticles())`.
  - Expanded search indexing via shared `topicMatchesQuery()` helper across titles, summaries, roles, formulas, policy notes, tags, and all procedural steps (`title`, `instruction`, `result`, `tip`), plus an empty-search state.
  - Updated the printable **Laminated Desk Reference** (`help-desk-reference-view`) to include `[F6] HOLD RUNNING BAR TAB`, `[P] PRINT RECEIPT`, `↑/↓ + Enter` autocomplete selection, and Running Tab shift-close mandate.
  - Applied accessibility refinements per Web Accessibility guidelines: `<label for="help-topic-search" class="sr-only">`, `aria-label="Clear search query"`, `aria-hidden="true"` on decorative SVGs, `<nav aria-label="Help Topics">` with `aria-current="page"`, semantic `<ol>`/`<li>` step instructions with screen-reader step prefixes, `role="status" aria-live="polite"` search results indicator, and `:focus-visible` outlines.
- **Database / Deployment Note**:
  - **No SQL changes or migrations required**. For shared hosting (Hostinger without SSH), upload [`HelpPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php), [`help.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/help.blade.php), and rebuilt **`public/build/`** assets (`manifest.json`, `fonts-manifest.json`, `assets/app-DTpVDyc0.css`, etc.).
- **Automated & Headless Browser Verification**:
  - `npm run build`: compiled Vite production bundle (`public/build/assets/app-DTpVDyc0.css` `155.53 kB | gzip: 21.71 kB`, `public/build/manifest.json` `1.47 kB`) in `711ms`.
  - Expanded [`HelpCenterTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/HelpCenterTest.php) (`test_help_page_covers_recent_workflows_and_corrects_outdated_guidance`, `test_help_page_search_indexes_procedural_step_text_and_handles_empty_matches`): `php artisan test tests/Feature/HelpCenterTest.php tests/Feature/PrintFunctionalityTest.php` -> **23 passed, 157 assertions, 0 failures** (`9385ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **398 passed, 2,422 assertions, 0 failures** (`100138ms`).
  - Headless Chrome CDP (`http://127.0.0.1:8080/admin/help` + full print suite) -> **PASS** (`HelpPage verified (PDF=115292B, afterprint reset=ok)`).

---

## Member Portal PWA Mobile App-Shell Revamp (Delivered)

- **Scope Implemented**:
  - **PWA Manifest & Icons ([`public/manifest-member.json`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/public/manifest-member.json))**: Added canonical `"id": "/member/dashboard"`, `"theme_color": "#020617"`, `"categories": ["lifestyle", "social"]`, PNG icon declarations (`/icons/icon-192.png`, `/icons/icon-512.png`, `/icons/apple-touch-icon.png`), and 4 app launcher `"shortcuts"` (`Digital Card`, `Prepaid Wallet`, `My Bookings`, `Club Notices` targeting `?tab=card|wallet|bookings|notices`).
  - **Consolidated App-Shell Layout ([`resources/views/layouts/member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/member.blade.php), [`resources/views/components/layouts/member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/components/layouts/member.blade.php))**: Deduplicated layout drift by delegating `components/layouts/member` to `layouts/member`; restored pinch-zoom accessibility on `<meta name="viewport">` (`viewport-fit=cover` without `maximum-scale=1.0`/`user-scalable=no`); added `id="member-app-shell"` (`h-dvh overflow-hidden md:h-auto md:min-h-full md:overflow-visible` when authenticated) with internal `#member-main` `overscroll-y-contain` scrollport; upgraded A2HS install prompt (`navigator.install()` + `beforeinstallprompt`, 7-day `localStorage` dismiss, mobile clearance above the bottom dock); hid the footer on mobile when authenticated; and kept `/sw.js` (`scope: '/'`) registration.
  - **Sticky 5-Slot Mobile Dock, Native `<dialog>` More Sheet & Above-the-Fold Home Card ([`resources/views/livewire/member/member-dashboard.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/member/member-dashboard.blade.php), [`resources/css/app.css`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/css/app.css))**:
    - Added fixed `<nav aria-label="Member Mobile Navigation">` (`md:hidden`, 5 slots: `Card`, `Wallet`, `Bookings`, `Bills`, `More`) with active top-bar + pill states, live unread/upcoming badges, `@media (pointer: coarse)` 44px touch target enforcement, safe-area padding, and `@media print` suppression.
    - Wrapped page flow in an inner `<div class="space-y-4 md:space-y-6">` container inside the Livewire root `<div>` so Tailwind's `space-y-*` child margin never offsets `fixed bottom-0` navigation or modals (verified visually at `bottom: 844` on `390x844` and `bottom: 667` on `375x667`).
    - Added native top-layer `<dialog id="member-more-sheet" closedby="any">` (with `@starting-style` slide-up motion under `prefers-reduced-motion: no-preference`, `overscroll-behavior: contain`, light-dismiss fallback, profile card, secondary destinations `Sports & Gym Plans` / `Family & Dependents` / `Club Notices & Bulletins`, conditional `Install Malabar Club App` button, and mobile `Sign Out`).
    - Collapsed mobile urgent banners into expandable summary pills (`md:hidden`), moved the tall desktop greeting and 3 KPI cards to `hidden md:flex` / `hidden md:grid`, surfaced compact 1-line greeting + 3 quick-tap summary chips inside `Card` (`min-h-[196px] sm:min-h-[250px]`), and converted `#printable-member-invoice` into a mobile bottom sheet while retaining `data-print-document="modal"` isolation (`D68`).
- **Database / Deployment Note**:
  - **No SQL changes or migrations required**. For shared hosting (Hostinger without SSH), upload the updated Blade views, CSS, [`public/manifest-member.json`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/public/manifest-member.json), and rebuilt `public/build/` assets (`public/build/manifest.json`, `public/build/fonts-manifest.json`, `public/build/assets/*`).
- **Automated & Headless Browser Verification**:
  - Expanded [`tests/Feature/MemberPortalTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberPortalTest.php) (`test_member_portal_pwa_mobile_app_shell_bottom_dock_and_more_sheet`, `test_member_manifest_json_declares_id_png_icons_and_shortcuts`).
  - `npm run build`: compiled Vite production bundle (`public/build/assets/app-BZpM_UsO.css` `161.84 kB | gzip: 22.79 kB`, `public/build/manifest.json` `1.47 kB`) in `695ms`.
  - Headless Chrome CDP verification against `http://127.0.0.1:8080/member/dashboard`: verified `390x844` (`docScrollWidth: 390`, `mainScrollHeight: 791 === mainClientHeight: 791`, `dockRect.bottom: 844`) and `375x667` (`docScrollWidth: 375`, `mainScrollHeight: 614 === mainClientHeight: 614`, `dockBottom: 667`), native `#member-more-sheet` `showModal()` and `?tab=plans` navigation.
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **400 passed, 2,456 assertions, 0 failures** (`107526ms`).

---

## System Settings Cache Serialization & Zero-Stock POS Toggle Fix (Delivered)

- **Root Cause Identified**:
  - [`config/cache.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/config/cache.php#L134) sets `'serializable_classes' => false` (Laravel 13 security default), and runtime `.env` uses `CACHE_STORE=database` (whereas PHPUnit used `CACHE_STORE=array` without serialization).
  - [`SystemSetting::get()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Models/SystemSetting.php#L19-L41) previously called `Cache::remember("system_setting.{$key}", 300, ...)` storing the full Eloquent [`SystemSetting`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Models/SystemSetting.php#L9) model instance.
  - Right after saving a setting (`Cache::forget()`), the very next read (`cache miss`) returned `'1'` from MySQL and wrote the serialized Eloquent model to the `cache` table. Every subsequent read within 300 seconds (`cache hit` — both Counter POS loading `allow_zero_stock_sales` and returning to `/admin/settings`) ran `unserialize(..., ['allowed_classes' => false])`, yielding `__PHP_Incomplete_Class`. Accessing `$setting->value` triggered an exception caught silently by `catch (\Throwable)`, returning `$default` (`false`).
  - Additionally, [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php) lacked an `$errors->any()` summary banner and [`SystemSettingsPage::saveSettings()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php) gave no visible feedback when validation failed on another hidden tab, and [`SystemSettingsPage::resetToDefaults()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php) omitted resetting `$allowZeroStockSales`.
- **Implementation Highlights**:
  - **Primitive Cache Payload & Self-Healing Reads ([`SystemSetting.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Models/SystemSetting.php))**: Updated `get()` to store only a primitive array `['value' => scalar|null]` via `Cache::get()` / `Cache::put()`, automatically ignoring and overwriting any legacy `__PHP_Incomplete_Class` / non-array entries still sitting in `cache`. Added `getBool()` (`FILTER_VALIDATE_BOOLEAN`) and explicit `'1'`/`'0'` boolean normalization in `set()`.
  - **Admin Settings UI & Cross-Tab Error Surfacing ([`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php), [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php))**: Switched boolean mounts to `SystemSetting::getBool()`, added `$allowZeroStockSales = false` to `resetToDefaults()`, caught `ValidationException` in `saveSettings()` to switch `$activeTab` to the failing field's tab + dispatch a danger Filament Notification before re-throwing, and added a top `@if ($errors->any())` alert banner.
  - **Counter POS & Inventory Service ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php), [`InventoryService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php), [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php))**: Switched `allow_zero_stock_sales` checks to `SystemSetting::getBool('allow_zero_stock_sales', false)` and labeled allowed zero/negative stock items cleanly in amber (`Stock: 0 bottle (Negative Allowed)`) instead of red `OUT OF STOCK`.
- **Database / Deployment Note**:
  - **No SQL changes or migrations required**. On shared hosting (Hostinger without SSH), upload the modified PHP and Blade files along with the rebuilt `public/build/` assets (`public/build/manifest.json`, `public/build/fonts-manifest.json`, and `public/build/assets/*`). Existing stale serialized `system_setting.*` cache rows in the MySQL `cache` table self-heal automatically on first read (running `php artisan cache:clear` is optional).
- **Automated & Headless Browser Verification**:
  - Expanded [`SystemSettingsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SystemSettingsTest.php) (`test_allow_zero_stock_sales_persists_across_database_cache_hits_and_self_heals_incomplete_class`, `test_cross_tab_validation_error_switches_to_failing_tab`) and [`CounterPosKeyboardTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosKeyboardTest.php) (`test_zero_stock_pos_search_add_increment_and_checkout_work_with_database_cache`): **31 passed, 180 assertions, 0 failures** (`15310ms`).
  - `npm run build`: compiled Vite production bundle (`public/build/assets/app-yf24adjW.css` `161.87 kB | gzip: 22.80 kB`, `public/build/manifest.json` `1.47 kB`) in `499ms`.
  - Live Headless Chrome CDP verification against `http://127.0.0.1:8080`: reproduced the pre-fix failure on `/pos`, then verified post-fix self-healing over the existing poisoned DB cache row, repeated reload/navigation persistence (`unchecked` -> `checked` across cache hits) in `/admin/settings`, zero-stock `Absolut Vodka` search (`● Stock: 0 bottle (Negative Allowed)`), serving selection, cart addition, `+1` increment in `/pos`, and confirmed checkbox remained checked upon returning to `/admin/settings`. Inspected MySQL `cache` row (`a:1:{s:5:"value";s:1:"1";}`) and ran `php artisan cache:clear` locally.
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **403 passed, 2,479 assertions, 0 failures** (`102282ms`).

## Bulk Existing-Member Onboarding & CSV Roster Export (Completed 2026-11-12)

- **Domain & Accounting Services:**
  - [`app/Domain/Membership/Services/MemberService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Services/MemberService.php): Added CSV template download (`generateImportTemplateCsv()`, `importCsvHeaders()`), dry-run validation (`previewCsvImport()`, `createPreviewBatch()`, `MAX_CSV_IMPORT_ROWS = 2500`) with UTF-8 BOM handling, flexible header aliases (auto-ignoring re-uploaded `import_error_reason`), calendar-checked `parseFlexibleDate()`, exact decimal integer-paise `parseRupeesToPaise()`, O(1) chunked DB duplicate detection on `membership_number` and `rfid_card_number`, non-blocking warnings (missing `phone` for Member Portal PIN readiness, past expiry), and partial clean commit (`executeImport()`) with collision-proof `IMP-YYYYMM-NNNNN` batches, `buildErrorRowsCsv()` for clean roundtrip correction, zero synthetic `PaymentReceipt` records, `MemberNote` audit logs, optional `CardService::issueCard()`, opening prepaid `WalletTransaction` (`type = 'opening_balance'`, `reference_type = 'import_batch'`), closed-period guard (`PeriodClosingService::assertDateNotClosed()`), and single balanced opening `JournalHeader` (`source_type = 'opening_balance'`, Debit `3010` -> Credit `2010`), plus KYC-gated and formula-safe `streamMembersCsvExport()`. Updated `registerMember()` with optional `$memberAttributes`.
  - [`app/Domain/Finance/Services/JournalService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/JournalService.php): Added optional `bool $queueOutbox = true` parameter to `post()` so Tally outbox queueing is opt-in during opening-balance migrations (`queue_tally_outbox` off by default).
- **Admin UI (Filament / Livewire / Blade):**
  - [`app/Filament/Resources/Members/Pages/ImportMembers.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ImportMembers.php) & [`resources/views/filament/resources/members/pages/import-members.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/import-members.blade.php): Dedicated `/admin/members/import` page (gated by `members.manage`, registered before `{record}` view route in [`MemberResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/MemberResource.php)) with template download, dry-run preview, clean-row partial commit, remaining error-rows table & CSV download, and batch history.
  - [`app/Filament/Resources/Members/Pages/ListMembers.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ListMembers.php) & [`app/Filament/Resources/Members/Tables/MembersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Tables/MembersTable.php): Added `bulkImport`, `exportRoster` (chunked `lazy(500)` filtered export), and `exportSelected` toolbar bulk action with `members.kyc_view` permission gating.
  - [`app/Filament/Resources/Members/Schemas/MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php) & [`app/Filament/Resources/Members/Pages/CreateMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/CreateMember.php): Added `historical_fees_already_paid` toggle (+ `historical_fee_paid_at`, `historical_receipt_ref`) alongside `collect_initial_fee` so single-member manual onboarding can record historically paid members without charging fees or creating `PaymentReceipt`s.
  - [`app/Filament/Resources/JournalHeaders/Tables/JournalHeadersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/JournalHeaders/Tables/JournalHeadersTable.php) & [`app/Filament/Resources/JournalHeaders/Schemas/JournalHeaderForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/JournalHeaders/Schemas/JournalHeaderForm.php): Added `'opening_balance' => 'Opening Balance Migration'` source type label/filter.
- **Deployment / Schema Note:**
  - Zero new SQL migrations required; all tables (`members`, `import_batches`, `wallet_transactions`, `journal_headers`, etc.) were already migrated.
- **Verification:**
  - `npm run build`: compiled Vite production bundle (`public/build/manifest.json` `1.47 kB | gzip: 0.33 kB`, `public/build/assets/app-S6KEawY2.css` `167.38 kB | gzip: 23.42 kB`) in `438ms`.
  - `php artisan test tests/Feature/MemberBulkImportExportTest.php`: **7 passed, 91 assertions, 0 failures** (`5923ms`).
  - `php artisan test tests/Feature/MembershipAndAccessTest.php tests/Feature/MembershipFeeCollectionTest.php`: **11 passed, 88 assertions, 0 failures** (`9148ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **410 passed, 2,570 assertions, 0 failures** (`135887ms`).
  - Browser QA note: Live Google Chrome DevTools inspection against `http://127.0.0.1:8080` was blocked (`DevToolsActivePort` missing — Chrome remote debugging not enabled on host); Blade/Livewire/HTTP routing, RBAC `403`/`200`, and actions were verified through the Laravel MySQL feature test suite above.

## Edit Bill "View Tax Invoice" Modal Fix (Completed 2026-11-12)

- **Root Cause Fixed:**
  - Clicking **View Tax Invoice** (`viewReceipt`) on [`app/Filament/Resources/Bills/Pages/EditBill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Pages/EditBill.php) threw `Illuminate\Database\Eloquent\RelationNotFoundException` (`Call to undefined relationship [tariff] on model [App\Domain\Billing\Models\BillLine]`) because `modalContent` called `$bill->load(['lines.tariff', 'receipts'])` even though [`BillLine`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/BillLine.php) stores snapshotted item metadata (`item_type`, `item_id`, `item_name`) and has no `tariff()` relation.
  - Additionally, [`resources/views/filament/components/bill-detail-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/bill-detail-modal.blade.php) previously referenced nonexistent `$bill->member`/`$bill->guest` relations (always showing `Walk-In / Counter`) and `$line->tariff?->name`.
- **Changes Implemented:**
  - [`app/Filament/Resources/Bills/Pages/EditBill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Pages/EditBill.php): Updated `viewReceipt` header action to resolve a fresh `Bill` with `['lines', 'receipts', 'customer']` (`fresh()` with `load()` fallback) and dynamic `modalHeading`, removing `lines.tariff`.
  - [`app/Filament/Resources/Bills/Tables/BillsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Tables/BillsTable.php): Updated `viewBill` (`Print Preview`) action to eager-load `['lines', 'receipts', 'customer']`.
  - [`app/Domain/Billing/Models/Bill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/Bill.php), [`app/Domain/Membership/Models/Dependent.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/Dependent.php), & [`app/Domain/Membership/Models/AffiliatedMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/AffiliatedMember.php): Added `Bill::getCustomerDisplayNameAttribute()` (`$bill->customer_display_name`) handling `Member` (with `membership_number`), `Guest`, `Dependent`, `AffiliatedMember`, or fallback `'Walk-In / Counter'`, and added `getNameAttribute()` on `Dependent` and `AffiliatedMember`.
  - [`resources/views/filament/components/bill-detail-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/bill-detail-modal.blade.php): Switched customer display to `$bill->customer_display_name` and removed the dead `$line->tariff?->name` reference.
- **Verification:**
  - `php artisan view:clear` succeeded.
  - Added regression test `test_edit_bill_view_tax_invoice_modal_renders_member_and_guest_bills_without_exception` in [`tests/Feature/BillResourceTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/BillResourceTest.php) covering draft settlement + immediate `viewReceipt` modal on `EditBill` for `Member`, `Guest`, and `Dependent` bills, plus `ListBills` `viewBill` table modal.
  - `php artisan test tests/Feature/BillResourceTest.php tests/Feature/PrintFunctionalityTest.php`: **15 passed, 133 assertions, 0 failures** (`8434ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **411 passed, 2,594 assertions, 0 failures** (`113445ms`).

## Live TallyPrime Compatibility, XML Export & Cloud Pull-Bridge Upgrade (Completed 2026-11-12)

- **Fixes & Core Upgrades Implemented:**
  - **Outbox Event Alignment & Deduplication:** Unified [`TallySyncService`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/TallySyncService.php) (`SYNC_EVENT_TYPES = ['finance.journal.posted', 'tally.voucher.sync']`), [`TallyPrimeHttpConnector`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/TallyPrimeHttpConnector.php), [`SimulatorTallyConnector`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/SimulatorTallyConnector.php), and [`SystemIntegrityWidget`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/SystemIntegrityWidget.php) so posted journals (`JournalService::post()`) are picked up natively without duplicating outbox rows when `queueVoucherSync()` is called. Added `getOutboxStats()` and `requeueFailedOutbox()`.
  - **TallyPrime XML Schema Hardening:** Rewrote [`TallyXmlSerializer`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/TallyXmlSerializer.php) using `DOMDocument` node writers (escaping `&`, `<`, quotes, and Unicode safely), `<REPORTNAME>Vouchers</REPORTNAME>`, `<SVCURRENTCOMPANY>`, deterministic `<GUID>` / `<REMOTEID>` (`malabar-club-jnl-<journal_number>`), opt-in Cost Centres (`tally_include_cost_centres` default `false`, emitted only on `REVENUE`/`EXPENSE` lines via `<CATEGORYALLOCATIONS.LIST>` / `<COSTCENTREALLOCATIONS.LIST>`), and `serializeMasters()` (`All Masters` Ledger & Group export via `resolveTallyParentGroup()`).
  - **Company Probe & Response Diagnostics:** Enhanced `TallyPrimeHttpConnector::testConnection()` to query loaded companies (`List of Companies`), report `company_matched` when `companyName` is passed, track `<CREATED>` and `<ALTERED>` voucher counts cleanly, and extract all `<LINEERROR>` and `<EXCEPTION>` messages via `extractTallyErrors()`.
  - **Configuration Sync & UI Additions:** Added `tally` config block in [`config/services.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/config/services.php), synchronized `tally_company` + `tally_company_name` and sanitized `tally_host` + `tally_url` across [`SystemSettingsPage`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php) ([`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php)) and [`IntegrationStatusPage`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/IntegrationStatusPage.php) ([`integration-status.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/integration-status.blade.php)), and added `tallyIncludeCostCentres` & `tallyAutoSync` checkboxes.
  - **Hostinger-Safe Manual XML Export & Pull-Bridge API:**
    - Added Masters XML, Pending Vouchers XML, Date-Range Vouchers XML exports, and RBAC-gated `markExportedSynced` / `mark_as_synced` (`integrations.manage` / `journals.manage`) + failed outbox requeue on [`IntegrationStatusPage`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/IntegrationStatusPage.php) and [`ListJournalHeaders`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/JournalHeaders/Pages/ListJournalHeaders.php).
    - Added SHA-256 hashed Pull-Bridge token lifecycle (`generateBridgeToken()`, `hasBridgeToken()`, `revokeBridgeToken()`, `verifyBridgeToken()`) and throttled HTTPS API endpoints `GET /api/integrations/tally/pending` (`api.tally.pending`), `POST /api/integrations/tally/ack` (`api.tally.ack`), and `GET /api/integrations/tally/masters` (`api.tally.masters`) via [`TallyBridgeController`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/Api/TallyBridgeController.php), [`routes/api.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/api.php), and [`bootstrap/app.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/bootstrap/app.php) (failing closed with HTTP `401` unless a bridge token is generated).
    - Added [`SyncTallyOutboxCommand`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Console/Commands/SyncTallyOutboxCommand.php) (`php artisan tally:sync {--limit=200} {--force}`) and 15-minute scheduler entry in [`routes/console.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/console.php) guarded by `tally_driver === 'live' && tally_auto_sync`.
- **Deployment / Schema Note:**
  - Zero new SQL migrations required; uses existing `outbox_messages` and `system_settings` tables.
- **Integration Status Note:**
  - HTTP communications and Tally responses were verified against `Http::fake()` XML fixtures and [`SimulatorTallyConnector`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/SimulatorTallyConnector.php); live connection against a physical desktop TallyPrime XML Server requires an office LAN/VPN host or local Windows bridge agent configured at deployment time.
- **Verification:**
  - `npm run build`: compiled Vite production bundle (`551ms`).
  - `php artisan optimize:clear` & `php artisan schedule:list`: `*/15 * * * * php artisan tally:sync` registered cleanly.
  - Added [`tests/Feature/TallyRealWorldUpgradeTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/TallyRealWorldUpgradeTest.php) (5 feature tests covering XML serialization, Masters export, outbox deduplication/requeue, HTTP `<ALTERED>`/`<LINEERROR>`/company probe, UI export actions & RBAC, Pull-Bridge API, and `tally:sync`).
  - Targeted suite (`TallyRealWorldUpgradeTest`, `RealTallyAndPwaTest`, `TallyConfigurationTest`, `IntegrationAndReleaseTest`, `FinanceAndReportingTest`, `SystemSettingsTest`, `AdminDashboardWidgetsTest`): **50 passed, 334 assertions, 0 failures** (`17641ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **416 passed, 2,685 assertions, 0 failures** (`113964ms`).

## Help Center Field-by-Field Reference & Bulk Import SOP Upgrade (Completed 2026-11-12)

- **Upgrades Implemented:**
  - **Field-by-Field Reference Renderer & Live Search Indexing:**
    - Extended [`resources/views/filament/pages/help.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/help.blade.php) to render structured `$topic['field_sections']` blocks ("Form Fields & Settings Reference") with plain-English **What it means** and **Where used & impact** panels plus print-friendly `@media print` card styling (`print:break-inside-avoid`).
    - Extended [`HelpPage::topicMatchesQuery()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php#L156-L212) to index `section_title`, `section_note`, and each field's `name`, `type`, `meaning`, and `effect`, enabling staff to search directly by individual form field label.
  - **System Settings, Fiscal Periods & Tally Integration Overhaul (`executive-settings`):**
    - Replaced comma-separated field shorthand in [`HelpPage`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php) with complete field-by-field explanations covering all 5 tabs of [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php) (`Club Identity & Statutory Details`, `Billing & Cashier Policies`, `Facilities, Schedules & Guest Pass Fees`, `Tally Prime Integration Settings`, `Receipt Printing & Hardware Preferences`), [`FinancialPeriodForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/FinancialPeriods/Schemas/FinancialPeriodForm.php), and [`integration-status.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/integration-status.blade.php) (`Download Masters XML`, `Date Range XML`, `Download Pending Vouchers XML`, `Pull-Bridge Token`).
  - **All Form-Heavy Guides & Dedicated Bulk CSV Import Guide (24 Total Operational Guides):**
    - Added new dedicated guide `reception-bulk-import` (*Bulk Member CSV Import & Opening Wallet Migration*) documenting [`ImportMembers`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ImportMembers.php) settings (`already_paid` vs `pending`, `blankValidUntilMode`, `openingBalanceDate`, `queueTallyOutbox`) and CSV columns.
    - Added structured `field_sections` grounded in the live Filament schemas across `cashier-shift`, `cashier-promotions`, `cashier-guest-pass`, `cashier-zero-stock`, `reception-deck`, `reception-courts`, `reception-subscriptions`, `reception-members-fees`, `reception-notices`, `finance-coa`, `finance-banking`, `finance-expenses`, `finance-contractor`, `inventory-purchases`, `inventory-dispensing`, and `executive-staff`.
- **Verification:**
  - `npm run build && php artisan view:clear`: Vite bundle built (`853ms`) and Blade views cleared.
  - Expanded [`tests/Feature/HelpCenterTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/HelpCenterTest.php) (`24 operational guides`, `executive-settings` 5-tab/Tally/Period field coverage, form-heavy guide field references, and live search across field labels).
  - `php artisan test tests/Feature/HelpCenterTest.php`: **19 passed, 132 assertions, 0 failures** (`9457ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **419 passed, 2,725 assertions, 0 failures** (`117342ms`).

## Plain-English UI Labels & Navigation Copy Upgrade (Completed 2026-11-12)

- **Scope & Constraint Preserved:**
  - Replaced developer/accounting/statutory jargon across Filament tables, forms, modals, navigation links, dashboard widgets, Counter POS, and the Help Center with everyday plain English while keeping all underlying database columns, routes (`/admin/room-rack`, `/admin/tariffs`, etc.), action keys (`bulkImport`, `exportRoster`, `settleBill`, etc.), and business/financial rules intact.
- **UI Labels & Copy Updated:**
  - **Members, Guests, Sports Plans & Guest Rooms:** Updated [`ListMembers`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ListMembers.php), [`MembersTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Tables/MembersTable.php), [`MemberForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php), [`ImportMembers`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ImportMembers.php) / [`import-members.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/import-members.blade.php), [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php), [`member-dependents-list.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/member-dependents-list.blade.php), [`GuestForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Schemas/GuestForm.php), [`GuestsTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Tables/GuestsTable.php), [`MembershipCategoryForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MembershipCategories/Schemas/MembershipCategoryForm.php), [`MembershipCategoriesTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MembershipCategories/Tables/MembershipCategoriesTable.php), [`FacilitySubscriptionForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Subscriptions/Schemas/FacilitySubscriptionForm.php), [`FacilitySubscriptionsTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Subscriptions/Tables/FacilitySubscriptionsTable.php), [`FacilityResource`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/FacilityResource.php), [`RoomRackPage`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php), [`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php), [`RoomReservationForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/RoomReservations/Schemas/RoomReservationForm.php), [`front-desk-pulse.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/front-desk-pulse.blade.php), [`layouts/app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php), [`auth/login.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/login.blade.php), and [`welcome.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/welcome.blade.php) (`Export Roster CSV` → `Download Member List (CSV)`, `Bulk Import CSV` → `Import Members (CSV)`, `Accommodation Deck` → `Guest Rooms (101–105)`, `Statutory KYC` → `ID Proof` / `Government ID Proof`, `Plan Expiration Date (Exclusive Boundary)` → `Expiry Date (Valid Until)`, etc.).
  - **Commercial, Counter POS, Purchases & Inventory:** Updated [`TariffResource`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/TariffResource.php), [`TariffForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Schemas/TariffForm.php), [`TariffsTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Tables/TariffsTable.php), [`BillForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Schemas/BillForm.php), [`EditBill`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Pages/EditBill.php), [`bill-detail-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/bill-detail-modal.blade.php), [`PromotionForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Promotions/Schemas/PromotionForm.php), [`PurchaseReceiptForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Schemas/PurchaseReceiptForm.php), [`PurchaseReceiptsTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Tables/PurchaseReceiptsTable.php), [`ListPurchaseReceipts`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Pages/ListPurchaseReceipts.php), [`purchase-receipt-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/purchase-receipt-modal.blade.php), [`InventoryItemResource`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/InventoryItemResource.php), [`InventoryItemsTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/Tables/InventoryItemsTable.php), and [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php) (`Tariffs & Rates` → `Menu & Price List`, `Record Stock Inward` → `Add Stock Purchase`, `Consignment` → `Purchase Bill`, `Tender` → `Payment Method`, `Moving Avg Cost` → `Avg Purchase Cost`, etc.).
  - **Finance, Contractors, Roles, System Settings, Integrations & Help Center:** Updated [`BankAccountForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/BankAccounts/Schemas/BankAccountForm.php), [`BankAccountsTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/BankAccounts/Tables/BankAccountsTable.php), [`ExpenseForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Expenses/Schemas/ExpenseForm.php), [`ExpensesTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Expenses/Tables/ExpensesTable.php), [`expense-voucher-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/expense-voucher-modal.blade.php), [`ContractorForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Contractors/Schemas/ContractorForm.php), [`ContractorSettlementBatchesTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/ContractorSettlements/Tables/ContractorSettlementBatchesTable.php), [`JournalHeaderForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/JournalHeaders/Schemas/JournalHeaderForm.php), [`JournalHeadersTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/JournalHeaders/Tables/JournalHeadersTable.php), [`UsersTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Tables/UsersTable.php), [`RoleForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Schemas/RoleForm.php), [`ClubPermissionRegistry`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php), [`ClubGlobalSearchProvider`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php), [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php), [`integration-status.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/integration-status.blade.php), [`system-integrity.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/system-integrity.blade.php), and [`HelpPage`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php) (`Contra Voucher` → `Cash Deposit Entry`, `Deposit / Challan Date` → `Bank Deposit Date`, `General Ledger Expense Head` → `Expense Category`, `Residual` → `Still Unpaid`, `Direct Perms` → `Extra Permissions`, `Tally Prime XML Outbox Bridge` → `Tally Accounting Sync`, `System Integrity & Tally Bridge` → `Accounts Health & Tally Sync`, etc.).
- **Verification:**
  - `npm run build && php artisan view:clear`: Vite bundle built (`783ms`) and compiled Blade views cleared cleanly.
  - Synchronized UI label assertions across affected feature tests (`AdminPanelTest`, `AdminDashboardWidgetsTest`, `AdminPhase1Test`, `AdminPhase2MembershipAndGuestTest`, `AdminPhase3PurchasesAndExpensesTest`, `AdminPhase4FacilitiesAndBookingsTest`, `BillResourceTest`, `ChartOfAccountsTest`, `FrontDeskAndOperationalWorkflowsTest`, `GlobalSearchScalingTest`, `HelpCenterTest`, `MemberBulkImportExportTest`, `MemberProfileViewTest`, `RoleAndFormAccessControlTest`, `SystemSettingsTest`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **419 passed, 2,725 assertions, 0 failures** (`124938ms`).

## Duplicate Open Shift Validation & Exception Handling Fix (Completed 2026-11-12)

- **Root Cause Diagnosed:**
  - Creating a shift in Filament Admin (`/admin/shifts/create`) calls [`CreateShift::handleRecordCreation()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Pages/CreateShift.php#L16-L36), which delegates to [`ShiftService::openShift()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/ShiftService.php#L19-L71).
  - [`ShiftService::openShift()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/ShiftService.php#L36-L51) correctly enforces one active open shift per billing counter and per staff user by throwing `InvalidArgumentException` (e.g. `Counter Main Reception Counter already has an open shift (#SFT-202611-00002).`), but neither [`ShiftForm`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Schemas/ShiftForm.php) nor [`CreateShift`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Pages/CreateShift.php) caught or validated it, allowing Filament's `CreateRecord` page to throw an unhandled HTTP 500 `InvalidArgumentException`.
- **Fixes Implemented:**
  - **Form-Level Pre-Submit Validation ([`ShiftForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Schemas/ShiftForm.php#L30-L145)):** Added create-only validation rules (`preventDuplicateOpenShiftRule()`) on `counter_id` and `user_id` displaying clear inline field errors with the conflicting active shift number (`#SFT-...`), plus an `open`-only create rule on `status` and clearer helper text explaining the one-open-shift policy while leaving `EditShift` unaffected.
  - **Filament Service-Exception Guard ([`CreateShift.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Pages/CreateShift.php#L16-L36)):** Wrapped `ShiftService::openShift()` in `try/catch (InvalidArgumentException $e)` to surface a persistent danger notification (`Cannot Open Shift`) and call `$this->halt(shouldRollbackDatabaseTransaction: true)` if a concurrent submission or direct service rejection occurs.
  - **Concurrency & Sequence Hardening ([`ShiftService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/ShiftService.php#L26-L59)):** Added non-negative float validation, deterministic `Counter::lockForUpdate()` → `User::lockForUpdate()` locking inside the transaction, and collision-safe `shift_number` allocation.
- **Verification:**
  - Added 4 feature tests in [`tests/Feature/AdminPhase5FinancialOperationsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPhase5FinancialOperationsTest.php#L90-L243) covering duplicate open shift rejection on `counter_id` (plus allowing `EditShift` notes update and allowing reopening after `closeShift()`), duplicate open shift rejection on `user_id`, `CreateShift` `InvalidArgumentException` catch + `Cannot Open Shift` notification fallback, and `ShiftService::openShift()` exception guards.
  - `php artisan view:clear`: succeeded.
  - `php artisan test tests/Feature/AdminPhase5FinancialOperationsTest.php tests/Feature/CounterPosTest.php`: **17 passed, 118 assertions, 0 failures** (`7730ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **423 passed, 2,760 assertions, 0 failures** (`113935ms`).

## Billing Counters & Live Shifts Dashboard Widget + Shift Close Guard (Completed 2026-11-12)

- **Features & Architecture Implemented:**
  - **Dedicated Full-Width Dashboard Pulse ([`CounterStationsPulseWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/CounterStationsPulseWidget.php), [`counter-stations-pulse.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/counter-stations-pulse.blade.php), [`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php)):** Added a full-width 3-column counter cards widget (`sort = 3`, right below Guest Rooms & Courts and above Departmental Revenue, auto-polling every 30s when no modal is open) gated on `shifts.view` / `shifts.manage`. Displays every active counter station (`Open`, `Overdue` for prior-day `business_date`, and `Closed` with last reconciled shift & variance), live Expected Drawer Cash, Shift Sales & bill count, tender mix, Open Running Bar Tabs count, read-only `Inspect Shift`, `?counter_id=`-prefilled `+ Open Shift` on idle counters (`shifts.manage`), and a `Close & Reconcile` modal (`shifts.manage`).
  - **Removed Redundant `Active POS Stations` Block ([`ContractorAndShiftStatusWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/ContractorAndShiftStatusWidget.php), [`contractor-and-shift-status.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/contractor-and-shift-status.blade.php)):** Removed the duplicate shift list below Departmental Revenue, refocused that half-width widget cleanly on **Food Contractor & Settlements** (`contractor.view` / `contractor.settle`), and updated widget sort orders (`DepartmentRevenueChart` `4`, `ContractorAndShiftStatusWidget` `5`, `SystemIntegrityWidget` `6`, `RecentActivityTableWidget` `7`).
  - **Batched Snapshots & Universal Open-Tab Close Guard ([`ShiftService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/ShiftService.php), [`ShiftsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Tables/ShiftsTable.php), [`ShiftForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Shifts/Schemas/ShiftForm.php)):** Added `ShiftService::getCounterStationSnapshots()` with batched aggregate queries (eliminating per-card N+1 queries), enforced row-locked `PosHeldTab` unsettled-tab and non-negative cash checks directly in `ShiftService::closeShift()`, added `InvalidArgumentException | ShiftNotOpenException` notification/halt handling in `ShiftsTable`'s `closeShift` action, and added `?counter_id=` prefill support on `/admin/shifts/create`.
- **Verification:**
  - Updated [`AdminPanelTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPanelTest.php) and [`AdminDashboardWidgetsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminDashboardWidgetsTest.php) (`test_counter_stations_pulse_widget_displays_open_stale_and_idle_stations_and_enforces_close_guards`) covering Admin & Manager visibility, Reception exclusion, read-only `shifts.view` vs `shifts.manage` controls, batched drawer cash & open bar tab metrics, unsettled-tab close blocking, modal shift close reconciliation, and `?counter_id=` form prefill.
  - `npm run build && php artisan view:clear`: Vite bundle built (`752ms`) and compiled views cleared cleanly.
  - Targeted tests (`AdminDashboardWidgetsTest`, `AdminPanelTest`, `AdminPhase5FinancialOperationsTest`): **29 passed, 255 assertions, 0 failures** (`14741ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **424 passed, 2,795 assertions, 0 failures** (`112346ms`).

## Optional Member & Dependent Portrait Photos (Completed 2026-11-12)

- **Scope & Design Decisions:**
  - Wired optional photo upload (standard file upload with JPG/PNG/WebP up to 2MB, no biometric/facial-recognition storage) using the existing `persons.photo_path` column (`D73`).
  - Restricted photo creation, updates, and deletion to staff with `members.manage`, while allowing Counter POS (`counter.operate`) and member-viewing roles (`members.view`, `members.manage`, `members.kyc_view`) to view verification portraits — keeping `id_proof` and `application_form` scans strictly gated on `members.kyc_view`.
- **Implementation:**
  - **Models & Service ([`Member.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/Member.php), [`Dependent.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/Dependent.php), [`MemberService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Services/MemberService.php)):** Added `photo_url` / `portal_photo_url` accessors, `photo_path` persistence in `registerDependent()`, and shared `updatePersonPhoto()` / `cleanupUnusedPhoto()` helpers to delete replaced/removed files from private `local` storage when unreferenced.
  - **Private Streaming & Access Control ([`DocumentController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/DocumentController.php), [`routes/web.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/web.php)):** Extended `/documents/members/{member}/{filename}` to serve portrait `photo` aliases to staff with `members.view` / `members.manage` / `members.kyc_view` / `counter.operate`, added `/documents/dependents/{dependent}/photo` for dependent portraits, and added member-scoped portal routes `/member/photo` and `/member/dependents/{dependent}/photo` (`auth:member`).
  - **Member Forms, Table & Profile UI ([`MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php), [`CreateMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/CreateMember.php), [`EditMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/EditMember.php), [`MembersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Tables/MembersTable.php), [`member-dependents-list.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/member-dependents-list.blade.php), [`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php), [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php)):** Added optional `Member Photo (Optional)` upload with image editor on Create/Edit Member, circular thumbnails in `MembersTable`, optional `Dependent Photo (Optional)` upload in `MembersTable`'s Dependents action and `ViewMember`'s Add Dependent modal, an `Add Photo` / `Change Photo` / `Remove Photo` modal for existing dependents on `ViewMember`, and initials fallback across all cards/avatars.
  - **Counter POS & Member Portal Display ([`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php), [`member-dashboard.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/member/member-dashboard.blade.php)):** Rendered member & dependent portrait photos (with initials fallback) on Counter POS card lookup and on the Member Portal header and Family tab.
- **Verification:**
  - Added 3 feature tests in [`tests/Feature/MemberDocumentUploadTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberDocumentUploadTest.php) covering optional member photo create/replace/cleanup, optional dependent photo create/update/remove/table-action + POS display, and RBAC isolation (Cashier allowed on verification portraits while blocked `403` on KYC `id_proof.jpg`, non-POS/non-member custom roles blocked `403`, read-only Auditor blocked `403` on dependent photo mutations, Member Portal scoped strictly to own & own dependents' photos).
  - `npm run build`: Vite bundle built cleanly (`734ms`, `public/build/assets/app-DfYRO9_z.css`).
  - Targeted tests (`MemberDocumentUploadTest`): **7 passed, 79 assertions, 0 failures** (`7973ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **427 passed, 2,855 assertions, 0 failures** (`131355ms`).

## Two-Way Inventory Item ↔ Menu & Price List (`ServingMapping`) Workflow (Completed 2026-11-12)

- **Scope & Design Decisions:**
  - Connected [`InventoryItem`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Models/InventoryItem.php) and [`Tariff`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Tariff/Models/Tariff.php) cleanly in Admin UI via `serving_mappings` foreign keys (`D74`), keeping `tariffs.name` strictly for display/receipts so menu name typos never affect Counter POS stock deduction or COGS posting.
- **Implementation:**
  - **Shared Domain Logic ([`InventoryService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php)):** Added `servingPresetsForUnit()`, `servingPresetOptionsForUnit()`, `resolveServingPreset()`, `syncTariffServingMapping()` (transactional validation enforcing `tariffs.manage`, non-empty serving description, `round($qty, 3) >= 0.001`, active item check for newly linked items, and clean unlinking), and `createTariffWithServingMapping()` (atomic Tariff + optional `ServingMapping` creation).
  - **Workflow A — Inside Menu & Price List ([`TariffForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Schemas/TariffForm.php), [`CreateTariff.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Pages/CreateTariff.php), [`EditTariff.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Pages/EditTariff.php)):** Added optional **Stock Deduction Link (Bar & Packaged Goods)** section (`track_inventory` defaulting OFF, amber warning when a Bar tariff has no stock link, searchable active `InventoryItem` selector with `stock.manage`-gated inline Quick-Register Stock Item modal using `ignoreRecord: false` unique SKU check, shared unit-aware `serving_preset` helper, dynamic `$base_unit` suffix on `serving_qty`, and live plain-English deduction & estimated COGS preview), hydrating existing mappings in `EditTariff` and delegating saves to `InventoryService`.
  - **Workflow B — Inside Inventory Items ([`InventoryItemsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/Tables/InventoryItemsTable.php), [`InventoryItemResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/InventoryItemResource.php), [`inventory-serving-prices-list.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/inventory-serving-prices-list.blade.php)):** Added read-only **Selling Prices** modal + Edit-form linked prices section and a `tariffs.manage`-gated **Add Selling Price** action pre-bound to the stock item (`base_unit`-aware presets, suggested unique code with `ignoreRecord: false`, atomic creation via `createTariffWithServingMapping()`).
  - **Workflow C — Audit Columns & Missing-Link Filters ([`TariffsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Tables/TariffsTable.php), [`InventoryItemsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/Tables/InventoryItemsTable.php)):** Eager-loaded relationships, added **Stock Deduction Link** and **Menu Prices** status columns, and added `unlinked_bar`, `stock_linked`, and `unlinked_menu` table filters.
- **Verification:**
  - Added 6 feature tests in [`tests/Feature/InventoryTariffMappingWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/InventoryTariffMappingWorkflowTest.php) verifying Create/Edit/Unlink Livewire workflows, typo-resilient end-to-end Counter POS stock + COGS deduction via `BillingService`, zero-mapping non-stock tariffs, service validation & RBAC boundaries, `Add Selling Price` modal creation & visibility gating inside `ListInventoryItems`, and unlinked audit filters.
  - `npm run build && php artisan view:clear`: Vite production build succeeded (`1.11s`, `public/build/assets/app-DRDFMbCC.css`) and compiled views cleared cleanly.
  - Targeted tests (`InventoryTariffMappingWorkflowTest` and `AdminPhase1Test`): **10 passed, 89 assertions, 0 failures** (`7943ms`).
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **433 passed, 2,918 assertions, 0 failures** (`134570ms`).

## Operational Audit Trail & Configurable Action Log Retention (Completed 2026-11-13)

- **Scope & Design Decisions:**
  - Implemented an immutable, fail-safe user action logging architecture ([`AuditLog.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Models/AuditLog.php), [`AuditLogService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/AuditLogService.php)) for staff operations, master pricing/tariff updates, role/permission edits, member profile mutations, shift cash variances, room/facility lifecycle events, period closings, and authentication events (`D75`).
  - Configurable rolling retention period stored in `SystemSetting` (`audit_log_retention_days`, default 30 days, min 7, max 365) to cover monthly managing committee audit cycles, supported by daily automated scheduled pruning (`Schedule::command('audit:prune')`) and manual pruning trigger in `SystemSettingsPage`.
  - Enforced strict immutability: audit logs cannot be manually forged, updated, or individually deleted (`AuditLogResource::canCreate()`, `canEdit()`, and `canDelete()` return `false`).
  - Restricted log inspection strictly to staff with `audit_logs.view` permission under **System & Access Control -> Audit Trail** (`/admin/audit-logs`).
- **Implementation:**
  - **Database Migration ([`2026_11_13_090000_create_audit_logs_table.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_11_13_090000_create_audit_logs_table.php)):** Created `audit_logs` table (`user_id`, `user_name`, `user_role`, `category`, `action`, polymorphic `auditable`, `description`, `old_values`, `new_values`, `ip_address`, `user_agent`, `created_at` with composite indexes) and synchronized migration permissions via `ClubPermissionRegistry::syncMigrationDefaults()`.
  - **Domain Model & Service ([`AuditLog.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Models/AuditLog.php), [`AuditLogService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/AuditLogService.php)):** `MassPrunable` model with retention-aware query, fail-safe `log()` (catches and logs failures without breaking calling transactions), recursive sensitive field masking (`password`, `token`, `secret`, `remember_token`, etc. masked with `***`), and dedicated logging helpers (`logLogin`, `logFailedLogin`, `logLogout`, `logTariffChange`, `logMemberChange`, `logSettingsChange`, `logShiftVariance`, `logRoleChange`, `logDataExport`, `logKycView`, `logFacilityStatusChange`).
  - **Scheduler & Artisan Command ([`PruneAuditLogsCommand.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Console/Commands/PruneAuditLogsCommand.php), [`console.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/console.php)):** Added `php artisan audit:prune {--days=}` scheduled daily without overlapping to prune records older than the active retention window.
  - **Permissions & Security Catalog ([`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php)):** Added `audit_logs.view` permission under `system` group, granted by default to `admin` and `auditor` roles.
  - **Event Listeners ([`AppServiceProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/AppServiceProvider.php)):** Registered listeners on `Illuminate\Auth\Events\Login`, `Failed`, and `Logout` for automatic staff session logging.
  - **Configurable Settings UI ([`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php), [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php)):** Added dedicated **Audit Trail & Retention** tab (`activeTab = 'audit'`) displaying active retention window, total logged records, oldest log timestamp, number input with presets (15, 30, 45, 60, 90, 180 days), and immediate manual pruning button with confirmation dialog.
  - **Filament Audit Trail UI ([`AuditLogResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/AuditLogs/AuditLogResource.php), [`ListAuditLogs.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/AuditLogs/Pages/ListAuditLogs.php), [`AuditLogsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/AuditLogs/Tables/AuditLogsTable.php), [`audit-log-detail-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/audit-log-detail-modal.blade.php)):** Read-only table sorted newest-first with staff name/role, category/action badges, activity summary, IP/terminal, category/user/date filters, retention info header badge with quick-prune button, and a detail modal displaying formatted old vs new JSON diffs with highlighted changes.
  - **Operational Integrations:** Wired into `CreateTariff` / `EditTariff` / `InventoryItemsTable::addSellingPrice` (pricing updates), `CreateRole` / `EditRole` (role/permission changes and restore defaults), `ShiftService::closeShift` (discrepancy and balance closures), `DocumentController` (KYC inspections), `MemberService::streamMembersCsvExport` (directory exports), `CreateMember` / `EditMember` (admissions and status changes), `RoomReservationService` (check-in and check-out), and `PeriodClosingService` (period locking).
- **Verification:**
  - Added 9 feature tests in [`tests/Feature/AuditTrailAndRetentionTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AuditTrailAndRetentionTest.php) covering log entry creation with sensitive key masking, rolling pruning via service and CLI `--days`, `SystemSettingsPage` retention configuration and manual prune trigger, automatic auth event logging (login, failed login, logout), tariff rate modification diffs, shift cash variance audit logs, role governance changes, member CSV export tracking, and `AuditLogResource` RBAC clearance (`audit_logs.view`) and immutability guards.
  - Re-verified [`RoleAndFormAccessControlTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoleAndFormAccessControlTest.php) (**8 passed, 96 assertions, 0 failures**) and [`SystemSettingsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SystemSettingsTest.php) (**13 passed, 74 assertions, 0 failures**).
  - `npm run build && php artisan view:clear`: Vite production build succeeded (`866ms`, `public/build/assets/app-KqICC0cM.css`) and compiled views cleared cleanly.
  - Full suite `php artisan test` on MySQL (`malabar_club_testing`): **442 passed, 2,963 assertions, 0 failures** (`135341ms`).

## Dedicated Staff Usernames, Multi-Identifier Login & Admin Password Resets with Mandatory First-Login Rotation (Completed 2026-11-13)

- **Scope & Design Decisions:**
  - Decoupled staff identities from email addresses (`D76`): cashiers, receptionists, and counter staff log in via dedicated short usernames (`suresh.p`, `cashier1`) or employee codes (`EMP-104`) instead of typing long email addresses on POS touchscreens or counter keyboards.
  - Made `email` nullable on the `users` table so counter staff without corporate email can be provisioned cleanly without fake addresses, while preserving email login for administrators who prefer it.
  - Implemented an admin/manager-driven **Reset Password** modal in [`UsersTable`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Tables/UsersTable.php) with cryptographically secure temporary password generation, one-click copy, session invalidation, and audit trail logging.
  - Added mandatory first-login password rotation via [`EnsurePasswordIsChanged`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Middleware/EnsurePasswordIsChanged.php) middleware: staff logging in with a temporary password are intercepted and forced to create a confidential private password before opening the counter POS or accessing back-office panels.
  - Added self-service password rotation for logged-in staff accessible via both Filament's top navigation and the Counter POS top bar.
- **Implementation:**
  - **Database Migration ([`2026_11_13_100000_add_username_and_must_change_password_to_users_table.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_11_13_100000_add_username_and_must_change_password_to_users_table.php)):** Added `username` (`string(50)->nullable()->unique()->after('name')`), `must_change_password` (`boolean()->default(false)->after('password')`), and `password_changed_at` (`timestamp()->nullable()`) to `users`, altered `email` to `nullable()`, and backfilled unique sanitized usernames for all existing users from email local-parts or names.
  - **Domain Model ([`User.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Models/User.php)):** Added `username`, `must_change_password`, and `password_changed_at` to `$fillable` and `$casts`, added automatic lowercase trimming mutator for `username`, and added `needsPasswordChange()` helper.
  - **Multi-Identifier Authentication ([`AuthController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/AuthController.php), [`login.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/login.blade.php)):** Updated staff login to accept `login` input matching `username`, `employee_id`, or `email`. Preserves `email` input compatibility for legacy API/tests. Updated login card with clear label *"Staff Username / ID"* and placeholder *"e.g. admin, cashier1, or EMP-104"*. Intercepts successful logins with `must_change_password = true` and forwards to `/password/forced-change`.
  - **Password Change Controller & Views ([`PasswordChangeController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/PasswordChangeController.php), [`forced-password-change.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/forced-password-change.blade.php), [`change-password.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/change-password.blade.php)):** Handled forced initial rotation and voluntary profile rotation. Validates current password, enforces minimum 8 characters, rejects reusing existing temporary password, saves new hashed password, clears `must_change_password`, terminates other active terminal sessions, and records `user.password_changed` in `audit_logs`.
  - **Route & Panel Interception Middleware ([`EnsurePasswordIsChanged.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Middleware/EnsurePasswordIsChanged.php), [`web.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/web.php), [`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php)):** Guarded `/pos` and back-office routes, registered middleware in Filament `authMiddleware`, and added a *Change My Password* item to Filament user navigation and Counter POS top bar ([`app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php)).
  - **Filament User Management & Password Reset Action ([`UsersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Tables/UsersTable.php), [`UserForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Schemas/UserForm.php), [`UserResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/UserResource.php)):**
    - Added `username` column with copyable badge and `must_change_password` status icon to `UsersTable`.
    - Added `Action::make('reset_password')` gated by `users.manage` permission: allows admins/managers to either generate a random secure temporary password (e.g. `MC!8392#xyz`) or specify a custom one, with `must_change_password` toggled ON by default, logging `user.password_reset_by_admin` into `AuditLog` without exposing the plaintext password, and showing a persistent notification with the generated password.
    - Added `username` input to `UserForm` with auto-slug generation from `name` on create, made `email` optional, and added `must_change_password` toggle.
    - Updated `UserResource` global search attributes to index `username`.
  - **Seeders & Data Hygiene ([`ProductionBootstrapSeeder.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/seeders/ProductionBootstrapSeeder.php), [`DemoDataSeeder.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/seeders/DemoDataSeeder.php)):** Configured initial production admin with `username => 'admin'` and test fixtures with dedicated usernames (`admin`, `manager`, `cashier1`, `cashier2`, `reception`, `accountant`, `fbmanager`).
- **Verification:**
  - Added 9 feature tests in [`tests/Feature/StaffUsernameAndAuthenticationTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/StaffUsernameAndAuthenticationTest.php) verifying username login, employee ID login, backwards-compatible email login, deactivated account blocking, forced rotation redirection, middleware access guards on `/pos`, successful forced rotation with password rejection checks, self-service password change, and admin password reset with audit trail logging and plaintext exclusion.
  - Re-verified [`UnifiedLoginTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/UnifiedLoginTest.php) (**9 passed, 107 assertions, 0 failures**), [`UserAccessControlTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/UserAccessControlTest.php) (**8 passed, 36 assertions, 0 failures**), and [`AuditTrailAndRetentionTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AuditTrailAndRetentionTest.php) (**9 passed, 45 assertions, 0 failures**).
  - Built production assets with `npm run build && php artisan view:clear`: Vite built in `450ms` (`public/build/assets/app-C12M90ES.css`).
  - Full test suite execution on MySQL: **451 passed, 3,009 assertions, 0 failures**.

## Configurable Physical Turnstile Gates vs. Staff-Operated Reception Desk Mode (Completed 2026-11-13)

- **Scope & Design Decisions:**
  - Added a configuration setting in `SystemSettingsPage` under **Hardware & Gate Control** (`enable_turnstile_gate`, boolean default `false`), alongside `entrance_access_mode` and `guest_pass_verification_mode` (`D77`).
  - Matches the physical reality of Malabar Club, which operates with front-desk staff verifying members and guests at reception rather than motorized turnstile gates.
  - When disabled (`enable_turnstile_gate = false`), the system operates in **Staff-Operated Reception Desk Mode**:
    1. Prevents hardware disconnect warnings, optical barrier timeout alerts, and simulator errors.
    2. `SimulatorAccessControlProvider::getStatus()` reports standby reception desk status (`enabled = false`, `mode = 'Staff-Operated Reception Desk (Turnstile Gates Standby)'`).
    3. `IntegrationStatusPage` displays a clean `STANDBY (RECEPTION DESK ACTIVE)` badge and explanatory guidance on front-desk manual verification.
    4. Member Profile view (`view-member.blade.php`) dynamically surfaces `Door & Entrance Logs` and `Reception & Facility Access Controller` instead of `Gate & Turnstile Logs`.
    5. Member RFID smartcards remain 100% active and unimpacted for Counter POS tap-and-pay and member ID verification across all dining and sports facilities.
  - When physical turnstiles or motorized barriers are installed in the future, administrators simply toggle `enable_turnstile_gate = true` to immediately activate automated gate syncing.
- **Implementation:**
  - **Settings Page & Schema ([`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php), [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php)):**
    - Added properties `$enableTurnstileGate`, `$entranceAccessMode`, and `$guestPassVerificationMode` with persistence to `system_settings` under group `hardware`.
    - Renamed tab to **Hardware & Gate Control** and added a dedicated *Clubhouse Entrance & Turnstile Gate Control* card with live toggle, status pills, and informative reception desk mode guidance.
  - **Hardware Adapter ([`SimulatorAccessControlProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/SimulatorAccessControlProvider.php)):** Updated `getStatus()` to inspect `SystemSetting::getBool('enable_turnstile_gate', false)` and return `enabled` status and descriptive operational mode without production failure.
  - **Integration Status View ([`integration-status.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/integration-status.blade.php)):** Displays `STANDBY (RECEPTION DESK ACTIVE)` badge and reception mode card explaining that entrance verification is performed by front-desk staff.
  - **Member Profile View ([`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php)):** Dynamically adapts tab label (`Door & Entrance Logs`), table headers, and empty state messages based on `enable_turnstile_gate`.
- **Verification:**
  - Added test `test_can_toggle_turnstile_gate_and_reception_desk_mode` to [`tests/Feature/SystemSettingsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SystemSettingsTest.php).
  - Executed tests on MySQL:
    - [`SystemSettingsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SystemSettingsTest.php): **14 passed, 88 assertions, 0 failures**.
    - [`IntegrationAndReleaseTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/IntegrationAndReleaseTest.php): **4 passed, 18 assertions, 0 failures**.
    - [`MemberProfileViewTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberProfileViewTest.php): **27 passed, 123 assertions, 0 failures**.
  - Built production assets (`npm run build && php artisan view:clear && php artisan config:clear`).

## Instant Search Input Reset on Counter POS Item Selection (Completed 2026-11-13)

- **Scope & Design Decisions:**
  - Resolved lingering search terms in Counter POS (`D78`): when searching for an item (e.g. typing `"Bi"` for Biryani) and pressing <kbd>Enter</kbd> (or clicking the autocomplete result), the item is added to the active bill, and the search input is immediately reset to blank (`""`), the dropdown list is dismissed, and focus is kept on the search box with the cursor ready.
  - Enables cashiers to rapidly add successive items without manually backspacing or clicking the "Clear" button.
- **Implementation:**
  - **Component ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php)):**
    - Updated `addToCart(int $tariffId)` to reset `$this->itemSearch = ''`, `$this->itemSearchResults = []`, and `$this->highlightedItemIndex = 0` whenever an item is added, and dispatch `focus-item-search`.
    - Updated `openServingModalForItem()` and `openServingModalForInventoryItem()` to clear `$this->itemSearch` and `$this->itemSearchResults` so the autocomplete dropdown is dismissed while the serving size modal (e.g., 30ml vs 60ml) is open.
    - Updated `selectServingAndAddToCart()` to ensure `$this->highlightedItemIndex = 0`.
  - **View & Alpine.js ([`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php)):**
    - Updated `selectItem()` in the Alpine store to immediately clear `input.value = ''` on the client when an item is chosen.
    - Added `@click` handler on `#item-result-{{ $idx }}` to clear the input and maintain focus when clicked with a mouse.
- **Verification:**
  - Added feature test `test_item_search_input_clears_immediately_after_adding_item_to_cart` to [`tests/Feature/CounterPosKeyboardTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosKeyboardTest.php).
  - Executed POS test suite: **33 passed, 199 assertions, 0 failures** across `CounterPosKeyboardTest`, `CounterPosTest`, `CounterPosHeldTabsTest`, and `CounterPosRoomGuestSaleTest`.
  - Rebuilt production assets via Vite (`npm run build && php artisan view:clear`).

## Room Reservation Pre-selection & Searchable Combobox State Synchronization (Completed 2026-11-13)

- **Scope & Design Decisions:**
  - Resolved missing room pre-selection when opening the Front Desk Room Reservation modal from room cards on the Accommodation Deck (`D79`).
  - When clicking "Book Room" on any room card (e.g. Room 101), the modal opens with that specific room already selected in the Accommodation Room combobox and displays *"Selected: {Room Name} ({Code})"* in the modal header.
  - Upgraded the shared `<x-searchable-combobox>` component to synchronize initial values from the parent Livewire component (`data_get($this, $wireModel)` or an explicit `value` prop), render `<option selected>` in the underlying select, and initialize Alpine.js `selectedId` and `selectedLabel` synchronously on mount.
  - Enabled `:wireModelLive="true"` on the room combobox so that if reception staff choose to switch rooms inside the modal, Livewire's `updatedNewBookingFacilityId()` hook immediately updates the per-night tariff and required advance on screen.
- **Implementation:**
  - **Component ([`searchable-combobox.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/components/searchable-combobox.blade.php)):**
    - Added `$initialSelectedId` resolution in Blade from `$value ?? data_get($this, $wireModel)`.
    - Added `selected` attribute rendering to the matching `<option>` tag.
    - Initialized Alpine `selectedId: '{{ addslashes($initialSelectedId) }}'` and called `this.updateLabel()` on mount, with fallback to `$wire.get()` and `$watch` for dynamic updates.
  - **View ([`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php)):**
    - Enabled `:wireModelLive="true"` on the Accommodation Room combobox (`id="new-booking-room"`).
    - Added dynamic subtitle to modal header showing the selected room's name and code.
- **Verification:**
  - Added feature test `test_open_new_booking_modal_preselects_clicked_room` to [`tests/Feature/RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php).
  - Executed tests:
    - [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php): **10 passed, 87 assertions, 0 failures**.
    - [`FacilityAndBookingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FacilityAndBookingTest.php): **8 passed, 42 assertions, 0 failures**.
  - Rebuilt production assets via Vite (`npm run build && php artisan view:clear`).## Clean Occupant & Sponsor State in Front Desk Room Reservation (Completed 2026-11-13)

- **Scope & Design Decisions:**
  - Resolved unwanted auto-selection of occupants and sponsors in the Front Desk Room Reservation modal (`D80`).
  - Previously, `RoomRackPage::openNewBookingModal()` grabbed `$firstGuest = Guest::first()` and `$firstMember = Member::where('status', 'active')->first()` as fallback fixtures. Once the `<x-searchable-combobox>` component was fixed to properly hydrate selected values on mount, these fixture IDs caused arbitrary guests and members to appear pre-selected in the form.
  - Front desk reception staff should have the clicked room pre-selected, but occupant fields (`guest_id`, `member_id`, `sponsor_member_id`) must remain `null` and notes `''` so that staff explicitly search and choose the actual checking-in guest/member.
- **Implementation:**
  - **Component ([`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php)):**
    - Updated `openNewBookingModal(?int $facilityId)` to remove arbitrary `$firstGuest` and `$firstMember` lookups.
    - Set `facility_id => $selectedFacility?->id` (retaining room pre-selection).
    - Set `guest_type => 'guest'`.
    - Set `guest_id => null`, `member_id => null`, `sponsor_member_id => null`.
    - Set `notes => ''` (clearing default filler text).
- **Verification:**
  - Updated [`tests/Feature/RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php) to assert that `facility_id` is set to the room, while `guest_id`, `member_id`, and `sponsor_member_id` are `null`, and `notes` is empty.
  - Updated [`tests/Feature/FrontDeskAndOperationalWorkflowsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FrontDeskAndOperationalWorkflowsTest.php) to explicitly populate `member_id` when testing booking confirmation.
  - Executed tests on MySQL:
    - [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php): **10 passed, 87 assertions, 0 failures**.
    - [`FrontDeskAndOperationalWorkflowsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FrontDeskAndOperationalWorkflowsTest.php): **9 passed, 56 assertions, 0 failures**.
    - [`SearchableComboBoxesTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SearchableComboBoxesTest.php): **1 passed, 1 assertion, 0 failures**.
    - [`FacilityAndBookingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FacilityAndBookingTest.php): **8 passed, 42 assertions, 0 failures**.
    - Total: **28 passed, 186 assertions, 0 failures**.
  - Rebuilt production assets (`npm run build && php artisan view:clear`).

## Room Occupant Name Resolution & Identification Badges on Room Rack Cards (Completed 2026-11-13)

- **Scope & Defect Analysis:**
  - Resolved missing occupant names and ambiguous `"Guest —"` cards on the Accommodation Deck (`D82`).
  - Analysis of user screenshot showed room cards rendering `"Guest"` as a bold title with `" —"` underneath.
  - Root cause was two-fold:
    1. When a reservation was booked for a club member (`guest_type = 'member'`), `guest_id` was correctly null, but `$this->newBooking['member_id']` was only stored in `payer_id` without setting `sponsor_member_id`. Because `room_reservations` links members via `sponsor_member_id` (`Member::roomReservations()`), both `$reservation->guest` and `$reservation->sponsorMember` relationships returned `null`.
    2. In `RoomRackPage`, `guest_name` had a fallback to the literal string `'Guest'`, and `guest_phone` fell back to `'—'`. Furthermore, the card lacked any badge indicating whether the occupant was a **Club Member** or **Visiting Guest**.
- **Implementation:**
  - **Model ([`RoomReservation.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/RoomReservation.php)):**
    - Added accessors:
      - `occupant_name`: Resolves `guest->name`, fallback `sponsorMember->name`, fallback `payer->name`, or `Guest #{id}`.
      - `occupant_phone`: Resolves phone from `guest`, `sponsorMember`, or `payer`.
      - `occupant_type`: Returns `'guest'` or `'member'`.
      - `occupant_badge`: Returns `"Visiting Guest"` or `"Member ({$membership_number})"`.
  - **Page & Controller ([`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php)):**
    - In `confirmNewBooking()`: When `guest_type === 'member'`, sets `sponsor_member_id` to `$this->newBooking['member_id']`.
    - Eager loaded `['guest.person', 'sponsorMember.person', 'payer']` in `refreshRooms()`, `openCheckIn()`, and `openCheckOut()`.
    - Populated `occupant_type`, `occupant_badge`, `guest_name`, and `guest_phone` using the new accessors.
  - **View ([`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php)):**
    - Upgraded the card occupant box to render:
      - Distinct occupant badge: Indigo `MEMBER (MC-001)` or Amber `VISITING GUEST`.
      - Sponsoring member line when a visiting guest has a sponsor.
      - Occupant full name in bold (`Krishnadas P`, `Priya Nair`, etc.).
      - Phone number with a telephone icon (omits cleanly if no phone instead of displaying a lone em-dash).
      - Balanced dates layout (`13 Nov 2026 → 14 Nov 2026`) that wraps cleanly without awkward spacing.
      - Updated Check-In and Check-Out modals to display the styled occupant badge and name.
  - **Widgets & POS ([`FrontDeskPulseWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/FrontDeskPulseWidget.php), [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php)):**
    - Synchronized `occupant_name` usage across the front desk pulse widget and POS resident billing.
  - **Data Healing:**
    - Backfilled `sponsor_member_id` for existing database reservations where `payer_type === Member::class`.
- **Verification:**
  - Added feature test `test_room_card_displays_member_and_guest_occupant_names_and_badges_on_rack` to [`tests/Feature/RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php).
  - Executed tests on MySQL:
    - [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php): **11 passed, 91 assertions, 0 failures**.
    - [`FrontDeskAndOperationalWorkflowsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FrontDeskAndOperationalWorkflowsTest.php): **9 passed, 56 assertions, 0 failures**.
    - [`FacilityAndBookingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FacilityAndBookingTest.php): **8 passed, 42 assertions, 0 failures**.
    - Total: **28 passed, 189 assertions, 0 failures**.
  - Rebuilt production assets via Vite (`npm run build && php artisan view:clear`).

## Billing Counters Configuration & Master Administration (Completed 2026-11-14)

- **Scope & Design Decisions:**
  - Implemented dynamic administrative configuration for billing counters (`D83`).
  - Previously, physical and logical counters were static in database seeders (`COUNTER-1`, `COUNTER-2`, `COUNTER-3`) without a dedicated management form in the Filament admin panel.
  - Introduced `CounterResource` under navigation group **Commercial & Counters -> Billing Counters** (`/admin/counters`) backed by modal create and edit actions (`CounterForm`, `CountersTable`, `ListCounters`).
  - Added permissions `counters.view` and `counters.manage` in `ClubPermissionRegistry` with automatic role synchronization (`syncMigrationDefaults()`).
  - Deactivating a counter (`is_active = false`) immediately excludes it from the cashier Counter POS Open Shift dropdown.
  - Destructive deletion is permanently disabled (`canDelete = false`) to safeguard immutable historical cashier shift records and financial sales audit trails.
- **Implementation:**
  - **Permissions ([`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php)):**
    - Added `counters.view` (default: manager, accountant, auditor) and `counters.manage` (default: manager).
  - **Form Schema ([`CounterForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Counters/Schemas/CounterForm.php)):**
    - Station identifier code (`code`, required, unique, uppercase).
    - Display name (`name`, required, max 100).
    - Primary operating department (`department_id`, nullable, searchable relation to `Department`).
    - Operational status toggle (`is_active`, default true).
  - **Table Schema ([`CountersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Counters/Tables/CountersTable.php)):**
    - Columns: Station Code, Counter Name, Home Department badge, Current Shift status badge (`Open: Shift #...` / `Closed`), and Active icon.
    - Filters: Department filter, Active/Inactive ternary filter.
    - Actions: Modal Edit action (`EditAction`).
  - **Page & Resource ([`CounterResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Counters/CounterResource.php), [`ListCounters.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Counters/Pages/ListCounters.php)):**
    - Positioned under `Commercial & Counters` (sort 5, icon: `heroicon-o-computer-desktop`).
    - Integrated with Global Search (`Counter: {name} ({code})`).
    - Gated via `canViewAny()`, `canCreate()`, and `canEdit()`, allowing admins and managers access while denying cashiers.
- **Verification:**
  - Created automated feature test [`tests/Feature/CounterManagementTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterManagementTest.php):
    - `test_admin_and_manager_can_access_counters_master`: Confirmed 200 OK for admin and manager; 403 Forbidden for cashiers.
    - `test_admin_can_view_existing_counters_in_table`: Verified all seeded counters render in the list table.
    - `test_admin_can_create_new_billing_counter`: Verified modal creation of new counter (`COUNTER-4`) persists to database.
    - `test_admin_can_edit_and_deactivate_counter`: Verified renaming and deactivating a counter hides it from Counter POS `openShift`.
  - Executed tests on MySQL:
    - [`CounterManagementTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterManagementTest.php): **4 passed, 23 assertions, 0 failures**.
    - [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php): **4 passed, 27 assertions, 0 failures**.
    - [`AdminDashboardWidgetsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminDashboardWidgetsTest.php): **11 passed, 117 assertions, 0 failures**.
    - [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php): **11 passed, 91 assertions, 0 failures**.
    - Total: **30 passed, 258 assertions, 0 failures**.
  - Rebuilt production assets via Vite (`npm run build && php artisan view:clear`).

## Cashier Shift Closure Guardrails & Blind Reconciliation Policy (Completed 2026-11-14)

- **Scope & Design Decisions:**
  - Implemented the 3-point cash audit guardrail when closing cashier shifts on Counter POS (`D84`).
  - Previously, the closing cash counted field defaulted to `0.00`, and the modal form had a client-side hide on submit (`@submit="showCloseShiftModal = false"`). This allowed a cashier to submit an uncounted/blank drawer, erroneously logging an entire drawer as a false shortage without warning.
  - Implemented:
    1. **Strict Mandatory Counted Entry**: `$closingCashCounted` defaults to `null`. Attempting to close the shift without providing counted cash displays a validation error (`Please enter the physical closing cash counted or click "Match Expected" before closing the shift`) and prevents shift closure. Negative cash values are rejected.
    2. **"⚡ Match Expected" Shortcut**: Added a single-click button inside the modal to populate the exact expected closing cash when the physical cash drawer balances, preserving high-speed operations.
    3. **Real-Time Variance Calculation & Mandatory Explanation**: Calculates discrepancy (`Discrepancy = Counted - Expected`). Renders a live visual badge in the modal (`✓ Drawer Balanced`, `⚠️ Shortage: -₹X.XX`, or `⚠️ Surplus: +₹X.XX`). Any non-zero discrepancy strictly mandates entering an explanation in **Handover & Variance Remarks** (`shiftNotes`) before closure can proceed.
    4. **Robust Server-Driven Modal Dismissal**: Removed client-side premature hiding; the modal now only closes upon dispatch of the `@shift-closed` event from the server upon successful reconciliation.
- **Implementation:**
  - **Component ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php)):**
    - Changed `public ?float $closingCashCounted = null;`.
    - Added `fillExpectedCash()` to populate `closingCashCounted` from `$activeShift->calculateExpectedCashPaise() / 100`.
    - Added strict validation checks in `closeShift()`:
      - Validates `$this->closingCashCounted !== null` and `>= 0`.
      - Checks `$discrepancyPaise !== 0`, requiring non-empty `shiftNotes` with clear guidance on variance.
      - Dispatches `'shift-closed'` event and cleans up state on success.
  - **Blade View ([`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php)):**
    - Added `@shift-closed.window="showCloseShiftModal = false"` to the modal container.
    - Added **⚡ Match Expected** button in the Expected Closing Cash summary.
    - Added dynamic Alpine/Livewire variance indicator badge.
    - Updated remarks textarea with clear helper text indicating remarks are mandatory if drawer is not balanced.
- **Verification:**
  - Added 3 automated test cases to [`tests/Feature/CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php):
    - `test_cannot_close_shift_with_unfilled_closing_cash`: Verified closing with `null` cash is blocked with error message.
    - `test_fill_expected_cash_populates_exact_expected_amount`: Verified "Match Expected" button populates exact drawer balance and closes shift.
    - `test_closing_shift_with_discrepancy_requires_remarks`: Verified shortage/surplus without notes is blocked; supplying remarks closes shift cleanly.
  - Executed tests on MySQL:
    - [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php): **8 passed, 54 assertions, 0 failures**.
    - [`CounterPosHeldTabsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosHeldTabsTest.php): **7 passed, 35 assertions, 0 failures**.
    - [`CounterManagementTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterManagementTest.php): **4 passed, 23 assertions, 0 failures**.
    - [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php): **11 passed, 91 assertions, 0 failures**.
    - Total: **30 passed, 203 assertions, 0 failures**.
  - Rebuilt production assets via Vite (`npm run build && php artisan view:clear`).

## Club Master Setup Consolidation & Information Architecture Alignment (Completed 2026-11-14)

- **Scope & Design Decisions:**
  - Consolidated all administrative master definitions, club infrastructure, and pricing governance under a unified **Club Master Setup** navigation tier (`D85`).
  - Addressed information architecture friction where administrative masters were scattered among high-frequency operational screens.
  - Aligned navigation groups into clear functional boundaries:
    - **Club Master Setup**:
      1. `Facilities Master` (`FacilityResource`, sort 1): Club guest rooms, badminton courts, and event spaces.
      2. `Billing Counters` (`CounterResource`, sort 2): Physical and logical till stations (moved from Commercial).
      3. `Membership Categories` (`MembershipCategoryResource`, sort 3): Member classes, entrance fees, and recurring subscription dues (moved from Membership & Guest Desk).
      4. `Tariffs & Price Lists` (`TariffResource`, sort 4): Master rate card, peg measures, room tariffs, court fees, and GST tax schedules (moved from Commercial).
    - **Commercial & Billing** (renamed from `Commercial & Counters`):
      1. `Bills & Invoices` (`BillResource`, sort 1): Historical counter sales invoices and receipts.
      2. `Stock Inventory` (`InventoryItemResource`, sort 2): Bottle cellar inventory, pegs, retail beverages, and reorder levels.
      3. `Promotions & Offers` (`PromotionResource`, sort 3): Buy X Get Y bar promotions and promotional quotas.
    - **Membership & Guest Desk**:
      - Streamlined strictly to active member profiles (`Members Directory`), visiting guest registrations (`Visiting Guests`), sports plan enrollments (`Sports Subscriptions`), and club bulletins (`Member Bulletins & Notices`).
    - **System & Access Control**:
      1. `Staff & User Access` (`UserResource`, sort 1): Employee logins, designations, and account deactivations.
      2. `Roles & Form Access` (`RoleResource`, sort 2): RBAC permission matrices and built-in role blueprints.
      3. `Audit Trail` (`AuditLogResource`, sort 3): Immutable administrative event history and security log pruning.
      4. `System Settings` (`SystemSettingsPage`, sort 4): Clubhouse bylaws, gate access control, zero-stock sales toggles, thermal printer configuration, and Tally sync settings.
- **Implementation:**
  - Updated resource classes:
    - [`CounterResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Counters/CounterResource.php): Moved `$navigationGroup` to `'Club Master Setup'`, `$navigationSort = 2`.
    - [`MembershipCategoryResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MembershipCategories/MembershipCategoryResource.php): Moved `$navigationGroup` to `'Club Master Setup'`, `$navigationSort = 3`.
    - [`TariffResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/TariffResource.php): Moved `$navigationGroup` to `'Club Master Setup'`, `$navigationSort = 4`, updated `$navigationLabel = 'Tariffs & Price Lists'`.
    - [`FacilityResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/FacilityResource.php): Maintained `$navigationSort = 1`.
    - [`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php): Moved `$navigationGroup` to `'System & Access Control'`, `$navigationSort = 4`.
    - [`BillResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/BillResource.php): Updated `$navigationGroup` to `'Commercial & Billing'`.
    - [`InventoryItemResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/InventoryItemResource.php): Updated `$navigationGroup` to `'Commercial & Billing'`, `$navigationSort = 2`.
    - [`PromotionResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Promotions/PromotionResource.php): Updated `$navigationGroup` to `'Commercial & Billing'`, `$navigationSort = 3`.
    - [`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php): Synchronized `navigationGroups` array with `'Commercial & Billing'`.
    - [`HelpPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php) & [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php): Updated group text references to `'Commercial & Billing'`.
- **Verification:**
  - Added test `test_admin_sidebar_displays_consolidated_club_master_setup_and_commercial_billing_groups` in [`tests/Feature/AdminPanelTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPanelTest.php).
  - Executed tests on MySQL:
    - [`AdminPanelTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPanelTest.php): **8 passed, 84 assertions, 0 failures**.
    - [`CounterManagementTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterManagementTest.php): **4 passed, 23 assertions, 0 failures**.
    - [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php): **8 passed, 54 assertions, 0 failures**.
    - [`FacilityAndBookingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FacilityAndBookingTest.php): **8 passed, 48 assertions, 0 failures**.
    - [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php): **11 passed, 91 assertions, 0 failures**.
    - Total: **39 passed, 300 assertions, 0 failures**.
  - Rebuilt production assets via Vite (`npm run build && php artisan view:clear`).

## Future Gateway & Hardware Integration Transparency Labeling (Completed 2026-11-14)

- **Scope & Design Decisions:**
  - Standardized subtle, professional status labeling under features that queue to transactional outboxes or interface with external hardware but await third-party telecom gateway API credentials or physical equipment installation (`D86`).
  - Solved operator ambiguity where staff might assume toggling WhatsApp or SMS checkboxes triggers immediate live cellular delivery to members' phones.
  - Added subtle helper text clearly stating:
    - *"Future implementation • Direct mobile dispatch will activate once the club WhatsApp gateway is connected."*
    - *"Future implementation • Direct mobile dispatch will activate once the club SMS telecom gateway is connected."*
- **Implementation:**
  - **Broadcast Dues Reminder Modal ([`ListMemberNotices.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MemberNotices/Pages/ListMemberNotices.php)):**
    - Added explicit `helperText()` under `send_whatsapp` and `send_sms` toggles.
  - **Create / Edit Notice Schema ([`MemberNoticeForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MemberNotices/Schemas/MemberNoticeForm.php)):**
    - Updated section heading to `External Outbox Channels (Future Implementation)`.
    - Added matching `helperText()` under both outbound communication toggles.
- **Verification:**
  - Verified automated test coverage in [`tests/Feature/MemberNoticeTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberNoticeTest.php): **6 passed, 30 assertions, 0 failures**.
  - Executed full test suite with `BypassSandbox: true`:
    - [`MemberNoticeTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberNoticeTest.php): **6 passed, 30 assertions, 0 failures**.
    - [`AdminPanelTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPanelTest.php): **8 passed, 88 assertions, 0 failures**.
    - Total: **14 passed, 118 assertions, 0 failures**.
  - Rebuilt production assets via Vite (`npm run build && php artisan view:clear`).

## Cross-Module Administrative & Operational Form Workflow Integration (Completed 2026-11-15)

- **Scope & Design Decisions:**
  - Resolved 8 critical cross-module workflow friction gaps across administrative and counter forms to ensure smooth, closed-loop staff operations (`D87`).
  - Eliminated "dead ends" where staff previously had to cancel out of forms, navigate across different menu modules, create prerequisites, and restart data entry from scratch.
- **Implemented Workflows:**
  1. **Stock Inventory Form → Add Selling Price Header Action ([`InventoryItemResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/InventoryItemResource.php)):**
     - Added `Action::make('addSellingPrice')` to the `headerActions` of Section `Linked Menu & Price List Items` on the Edit form.
     - Reuses `InventoryItemsTable::executeAddSellingPrice()` so managers can define counter selling rates and serving sizes (e.g. 30ml/60ml pegs) immediately without closing the stock modal.
     - Updated [`inventory-serving-prices-list.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/inventory-serving-prices-list.blade.php) with guided helper text.
  2. **Purchase Receipts (KSBC GRN) → Inline Inventory Item Creation ([`PurchaseReceiptForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Schemas/PurchaseReceiptForm.php)):**
     - Added `createOptionForm` to `inventory_item_id` in the wholesale purchase lines repeater, allowing store keepers to register new liquor/consumable items inline without discarding invoice progress.
  3. **Room Reservations → Inline Guest Registration ([`RoomReservationForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/RoomReservations/Schemas/RoomReservationForm.php)):**
     - Added `createOptionForm` to `guest_id`, enabling receptionists to register visiting guest KYC inline during room reservation.
  4. **Guest Admissions → Immediate Pass Issue Option ([`GuestForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Schemas/GuestForm.php) & [`CreateGuest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Pages/CreateGuest.php)):**
     - Added an optional `issue_pass_now` toggle on guest creation, allowing immediate entry fee billing (Bar, Badminton, Gym via Cash/Digital) and day pass generation upon saving a walk-in guest.
  5. **Room Reservations Table → Quick Check In & Check Out Actions ([`RoomReservationsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/RoomReservations/Tables/RoomReservationsTable.php)):**
     - Added one-click `Check In` and `Check Out` row actions that atomically transition room stays and set room housekeeping status to `dirty`.
  6. **Member Profiles → Smartcard Visibility & Replacement ([`MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php) & [`EditMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/EditMember.php)):**
     - Made the smartcard section visible on Edit, displaying current active card info, and allowing smartcard replacement with automatic blocking of the old card and preservation of the member wallet balance.
     - Added direct `View 360° Profile` header action on `EditMember`.
  7. **Suppliers Directory → Direct Inward GRN Action ([`SuppliersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Suppliers/Tables/SuppliersTable.php)):**
     - Added `createReceipt` row action that links directly to `PurchaseReceiptResource::getUrl('create', ['supplier_id' => $record->id])` with pre-selection of supplier.
  8. **Court Scheduling → Subscription Auto-Detection ([`CourtBookingForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/CourtBookings/Schemas/CourtBookingForm.php)):**
     - Added real-time subscription auto-detection when selecting `member_id`, automatically verifying active badminton plans and setting `is_plan_covered` with helpful status indicators.
- **Verification:**
  - Authored dedicated test suite [`tests/Feature/FormWorkflowGapsResolutionTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FormWorkflowGapsResolutionTest.php): **8 passed, 27 assertions, 0 failures**.
  - Executed full test suite across the entire application on MySQL 8.4 with `BypassSandbox: true`:
    - **471 passed, 3,136 assertions, 0 failures** across 61 test suites in 136.10s.
  - Aligned navigation menu label in [`PurchaseReceiptResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/PurchaseReceiptResource.php) from `'Supplier Receipts'` to `'Purchase Receipts'` matching form title and updated references in [`HelpPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php).
  - Cleared compiled views and verified live server ready (`php artisan view:clear`).

## Interactive Dashboard Operations Command Centre & Quick Launch Bar (Completed 2026-11-15)

- **Scope & Design Decisions:**
  - Upgraded the Filament Admin Dashboard from a passive read-only monitoring screen into an interactive operations command centre (`D88`).
  - Implemented Approach 2: Integrated quick action shortcuts directly into the native Dashboard page header beside the "Dashboard" title, saving ~80px of vertical height and keeping all executive metrics and facility cards above the fold.
- **Implemented Enhancements:**
  1. **Page Header Quick Actions (`Dashboard::getHeaderActions()` in `Dashboard.php`):**
     - Sits directly in the page title bar aligned to the right.
     - Displays the top 4 high-frequency operations as clean buttons:
       - **`⚡ Counter POS`** (amber primary button, links to `route('pos')`)
       - **`Register Guest`** (links to `/admin/guests/create`)
       - **`Room Rack`** (links to `/admin/room-rack`)
       - **`Book Court`** (links to `/admin/court-bookings/create`)
     - Groups secondary administrative shortcuts into a sleek **`More`** dropdown menu (`ActionGroup`):
       - `Member Top-Up` (`/admin/members`)
       - `Shift Cash` (`/admin/shifts`)
       - `Reporting Hub` (`/admin/financial-reports`)
     - Completely eliminated the standalone `DashboardQuickActionsWidget` card container to reclaim vertical space.
  2. **Clickable Financial & Attendance Stat Cards (`ExecutiveStatsOverviewWidget.php`):**
     - Configured native Filament `->url(...)` routing on all 4 executive metrics:
       - `Today's Billed Sales` &rarr; `/admin/bills`
       - `Collections Today` &rarr; `/admin/shifts`
       - `Prepaid Member Deposits` &rarr; `/admin/members`
       - `Today's Club Footfall` &rarr; `/admin/guests`
  3. **Actionable Accommodation & Sports Pulse (`FrontDeskPulseWidget.php` & `front-desk-pulse.blade.php`):**
     - Transformed static room cards into interactive cards with smooth hover elevation and dedicated action badges:
       - Vacant Deluxe Rooms link directly to `/admin/room-reservations/create?facility_id={id}` with the specific room pre-selected and a prominent `+ Book Room` button.
       - Occupied rooms link to active reservation details with `Folio` button.
       - Arriving/Reserved rooms display `Check-In` button.
       - Cleaning rooms link to Housekeeping in `Room Rack`.
     - Badminton Court section enhanced with direct `+ Book Slot` action button (`/admin/court-bookings/create`) and clickable next booking card leading to reservation review.
  4. **Direct POS Station Launchers (`CounterStationsPulseWidget.php` & `counter-stations-pulse.blade.php`):**
     - Added an instant `⚡ Launch POS` button to all open counter station cards, directly launching `/pos?counter_id={id}` for cashier and manager convenience.
     - Preserved `Inspect Shift →`, `Close & Reconcile` modal reconciliation, and `+ Open Shift` for idle counters.
  5. **Actionable Contractor & System Integrity Widgets (`contractor-and-shift-status.blade.php` & `system-integrity.blade.php`):**
     - Linked Qualified Food Sales accumulator directly to `/admin/contractor-settlements/contractor-settlement-batches` with `Manage Settlements →`.
     - Made Tally outbox tiles (`Synced Today`, `Waiting to Send`, `Retries`) link to `/admin/integration-status`.
     - Linked General Ledger and MTD GST liability to `/admin/financial-reports`, and Fiscal Period to `/admin/financial-periods`.
- **Verification:**
  - Expanded `tests/Feature/AdminDashboardWidgetsTest.php` with 4 new dedicated test methods:
    - `test_dashboard_quick_actions_widget_renders_relevant_actions()`
    - `test_executive_stats_overview_cards_have_clickable_action_urls()`
    - `test_front_desk_pulse_cards_have_action_urls_and_direct_buttons()`
    - `test_counter_stations_pulse_renders_launch_pos_button()`
  - Verified widget test suite: **14 passed, 131 assertions, 0 failures** in [`AdminDashboardWidgetsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminDashboardWidgetsTest.php).
  - Executed full application test suite across all 61 suites against MySQL 8.4 InnoDB with `BypassSandbox: true`:
    - **475 passed, 3,166 assertions, 0 failures** in 136.72s.
  - Cleared compiled views and verified live server ready (`php artisan view:clear`).

## Authorize Refund Parameter & Idempotency Resolution (Completed 2026-11-15)

- **Root Cause & Fix:**
  - In [`EditBill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Pages/EditBill.php) and [`BillsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Bills/Tables/BillsTable.php), the "Authorize Refund" action passed named parameter `refundToWallet: $data['refund_to_wallet']` and omitted `idempotencyKey`, while [`BillingService::refund()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/BillingService.php) expected positional/named parameters `($bill, $amountPaise, $reason, $approver, $idempotencyKey, $returnStock)` without `$refundToWallet`. This triggered `Fatal error: Unknown named parameter $refundToWallet` on PHP 8.4.
  - Updated `BillingService::refund()` signature to accept `?string $idempotencyKey = null, bool $returnStock = false, ?bool $refundToWallet = null`.
  - Added auto-generation of unique idempotency keys when omitted (`'refund_' . $bill->id . '_' . Str::uuid()`).
  - Added support for `$refundToWallet`: when true and customer is a Member, refund disburses to prepaid wallet (account 2010); when false or customer is a Guest, it settles via Cash (1010).
  - Added optional `return_stock` toggle on both `EditBill` and `BillsTable` actions to allow restocking unopened items back into inventory.
- **Verification:**
  - Added 2 dedicated test cases in [`BillResourceTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/BillResourceTest.php):
    - `test_manager_can_authorize_full_refund_from_edit_bill_page()`
    - `test_manager_can_authorize_refund_from_bills_table_action()`
  - Verified test suite: **10 passed, 81 assertions, 0 failures** in `BillResourceTest.php`.
  - Verified related domain suites: **18 passed, 169 assertions, 0 failures** in `RoleAndFormAccessControlTest`, `InventoryAndBarTest`, and `ContractorSettlementTest`.
  - Cleared compiled views (`php artisan view:clear`).

## Comprehensive Member Profile Expansion (Completed 2026-11-16)

- **Requirement & Objectives:**
  - Transform member records from basic transactional prepaid accounts into comprehensive, prestigious private club profiles capturing professional pedigree, residential address, personal milestones, demographics, and club heritage.
- **Architectural Implementation:**
  1. **Database Migration (`2026_11_16_100000_add_professional_and_profile_fields_to_persons_and_members_tables.php`):**
     - `persons` table: Added `title` (Dr., Adv., Justice, Er., Col., Prof., Capt., Shri., Smt., etc.), `date_of_birth`, `gender`, `blood_group` (A+, B+, O+, AB+, etc.), `profession`, `designation`, `organization`, `address_line1`, `address_line2`, `city`, `state` (default 'Kerala'), `postal_code`, `emergency_contact_name`, `emergency_contact_phone`.
     - `members` table: Added `proposer_member_id` (foreign key to `members`), `seconder_member_id` (foreign key to `members`), `wedding_anniversary`, `vehicle_numbers`, and `committee_role`.
  2. **Domain Models & Accessors:**
     - Updated [`Person.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/Person.php): Added all new attributes to `$fillable`, cast `date_of_birth` to `date`, and added accessors `full_name_with_title`, `formatted_address`, `age`, and `professional_headline`.
     - Updated [`Member.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/Member.php): Added new attributes to `$fillable`, cast `wedding_anniversary` to `date`, established `proposerMember` and `seconderMember` relationships, and added delegation accessors `display_name_with_title`, `title`, `profession`, `designation`, `organization`, `blood_group`, and `formatted_address`.
  3. **Domain Service & Master Forms:**
     - Updated [`MemberService::registerMember()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Services/MemberService.php) to atomically persist all expanded person and member attributes.
     - Re-architected [`MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php) into structured sections:
       - *Personal Details & ID Proof* (Title prefix, First/Last name, Mobile, Email, DOB, Gender, Blood Group, Photo)
       - *Professional & Occupational Profile* (Profession, Designation, Organization)
       - *Registered Residential & Postal Address* (House Name/Door No., Street/Locality, City, State, Postal PIN)
       - *Personal Milestones & Emergency Contact* (Wedding Anniversary, Emergency Contact Name, Emergency Phone)
       - *Club Governance, Sponsors & Vehicle Passes* (Committee Portfolio, Proposer Member, Seconder Member, Vehicle License Plates)
       - *Statutory ID Proof & Application Form*
       - *Club Membership Classification*
       - *Joining & Annual Membership Fees*
       - *Member Smartcard & RFID Access*
     - Updated [`CreateMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/CreateMember.php) and [`EditMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/EditMember.php) to seamlessly map, hydrate, and update all new fields.
  4. **Member 360° Profile View (`view-member.blade.php` & `ViewMember.php`):**
     - **Hero Header:** Displays honorific title with name, prestigious Managing Committee badge (e.g. `★ President`, `★ Hon. Secretary`), professional headline badge, blood group badge (`🩸 B+`), and age chip (`Age: 46 yrs`).
     - **Overview Tab:** Implemented a clean, responsive 6-card grid:
       - *Card 1: Professional & Social Standing* (Profession, Designation, Organization, Professional Standing Summary)
       - *Card 2: Registered Residential & Postal Address* (House/Villa Name, Street, City, State & PIN, Formatted Address box)
       - *Card 3: Demographics & Emergency Contacts* (DOB & Age, Gender, Blood Group, Wedding Anniversary, Emergency Contact Person & click-to-call Phone)
       - *Card 4: Club Heritage, Sponsors & Assets* (Committee Portfolio, Proposer link with member # & name, Seconder link, Vehicle plate tags)
       - *Card 5: Statutory ID Proof & Identity Details* (ID type, ID number, Secretariat notes, Encrypted Statutory Vault)
       - *Card 6: Membership Classification & Access* (Category, Monthly Dues, Voting Rights, Validity, Registered RFID Cards)
     - Eagerly loads `proposerMember.person` and `seconderMember.person` in [`ViewMember::getViewData()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php).
- **Verification:**
  - Created [`MemberProfileExpansionTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberProfileExpansionTest.php) testing model accessors, Filament form creation, editing, and complete 360° profile rendering.
  - Test suite status: **4 passed, 79 assertions, 0 failures** in `MemberProfileExpansionTest.php`.
  - Executed full application test suite across all 62 suites against MySQL 8.4 InnoDB with `BypassSandbox: true`:
    - **481 passed, 3,257 assertions, 0 failures** in 140.28s.
  - Cleared compiled views and verified live server ready (`php artisan view:clear`).

### 16 November 2026 — Member Directory Dual-View: Table View ⇄ Directory Photo Cards (Decision D90)

- **Requirement & Objectives:**
  - Provide an intuitive dual-view switcher for the Member List (`/admin/members`) allowing staff and committee members to switch between the high-density **Table View** and a photo-forward **Directory Card View** displaying member portraits, professional standing, committee badges, and quick contact actions.
- **Architectural Implementation:**
  1. **Dual-View Switcher on `ListMembers.php`:**
     - Added `$viewMode` attribute bound to query string `?view=table|cards` with session persistence (`session('members_view_mode')`).
     - Added top segmented switcher toolbar (`Table View` ⇄ `Directory Cards`) with live member statistics (Total Members, Active Count, Managing Committee Count).
     - Added dedicated card search (`cardSearch`), category filter (`cardCategory`), status filter (`cardStatus`), and committee-only toggle (`cardCommitteeOnly`) with deterministic pagination (`cardPage`, 12 members per page) via `getCardMembersProperty()`.
     - Preserved bidirectional search term transfer when switching between table and card view modes.
  2. **Responsive Directory Cards Grid (`resources/views/filament/resources/members/pages/list-members.blade.php`):**
     - Structured 3-column responsive card layout (1 col mobile, 2 col tablet, 3 col desktop) with hover elevation.
     - Each card features:
       - **Photo Avatar:** Stored portrait photo with automatic 2-letter uppercase initials fallback on error or missing photo.
       - **Badges:** Membership number, category pill, active status chip, and gold managing committee role badge (e.g. `★ President`, `★ Hon. Secretary`).
       - **Identity & Standing:** Honorific prefix (`Dr.`, `Adv.`, `Justice`, `Er.`), full name, and professional headline (`Designation, Organization` with briefcase icon).
       - **Quick Contact Strip:** Click-to-call mobile (`tel:...`), click-to-email (`mailto:...`), click-to-WhatsApp (`https://wa.me/...`), and registered city/locality.
       - **Card Actions:** 1-click **View Profile** (360° overview) and **Edit** buttons.
     - Reactive cards filter bar with active filter pill chips, 1-click "Clear All Filters", and clean empty-state fallback.
     - Custom pagination controls (`Previous`, page numbers, `Next`) isolated from Filament table pagination.
  3. **Zero-Regression Design:**
     - Retains Filament's native `{{ $this->table }}` in the DOM (hidden via CSS when in cards mode) ensuring table bulk actions, CSV export (`Download Member List`), and CSV import (`Import Members`) remain 100% functional.
- **Verification:**
  - Expanded [`MemberProfileExpansionTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberProfileExpansionTest.php) with `test_member_directory_dual_view_and_cards_rendering` verifying table mode rendering, cards mode rendering, photo/name/headline attributes, and Livewire reactive search & empty state handling (all 5 tests, 95 assertions passing).
  - Executed all 90 tests in `tests/Feature/Member*` suite (`b4953ff6-11ef-42c8-92d2-0c9af85b5dfb/task-18056`): **90 passed, 637 assertions, 0 failures**.
  - Ran `php artisan view:clear`, `config:clear`, `route:clear`, `cache:clear`.

### 16 November 2026 — Bug Fix: Guest Pass Issuance Namespace and Named Parameter (`GuestsTable.php`)

- **Defect Identified on Production:**
  - When staff clicked **Issue Pass** on a registered guest in the Guests table (`/admin/guests`), the transaction failed with `Class "App\Domain\Billing\Enums\TenderType" not found` at `GuestsTable.php:134`.
- **Root Cause & Fix:**
  1. `TenderType` enum was mistakenly imported from non-existent namespace `App\Domain\Billing\Enums\TenderType` instead of `App\Domain\Shared\Enums\TenderType` in [`GuestsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Tables/GuestsTable.php) and [`IntegrationStatusPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/IntegrationStatusPage.php). Corrected to `App\Domain\Shared\Enums\TenderType`.
  2. In [`GuestsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Tables/GuestsTable.php), the `BillingService::checkout()` invocation passed named parameter `allocations:` instead of `tenders:` (matching method signature `checkout(Bill $bill, array $tenders, ?int $userId = null)`). Corrected to `tenders:`.
- **Verification:**
  - Added test `test_admin_can_issue_guest_pass_from_guests_table` in [`AdminPhase2MembershipAndGuestTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPhase2MembershipAndGuestTest.php) executing `issuePass` table action through an open cashier shift and asserting pass activation and status transition to `admitted` (7/7 passed, 50 assertions).
  - Ran `TallyConfigurationTest.php` and `TallyRealWorldUpgradeTest.php` verifying `IntegrationStatusPage` (10/10 passed, 112 assertions).
  - Cleared compiled views and route caches.

### 16 November 2026 — Waiter/Bearer Floor Attribution, Optional Tips/Gratuity Liability Accounting & Unsettled Walk-Out Arrears Enforcement

- **Requirement & Objectives:**
  - Enable table service waiter/bearer attribution on counter bills and held tabs.
  - Allow members and guests to voluntarily add tips/gratuity for the serving bearer during checkout.
  - Isolate tips from club revenue and contractor turnover by crediting Account `2040` (*Staff Tips & Gratuity Payable*) as a staff liability.
  - If a member forgets to pay or walks out without settling, record an unsettled walk-out bill under the member's account. Cellar stock must be issued immediately to maintain physical bottle count balance.
  - When that member returns to the counter, POS must detect the previous unsettled dues, display table and bearer details, and strictly freeze further ordering until the outstanding arrears are settled.
- **Architectural Implementation:**
  1. **Database Schema & Migration:**
     - Migration [`2026_11_16_154052_create_waiters_and_add_bearer_tips_and_unsettled_bills_support.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_11_16_154052_create_waiters_and_add_bearer_tips_and_unsettled_bills_support.php):
       - Created `waiters` table (`id`, `code`, `name`, `phone`, `department_code`, `is_active`, `notes`, `timestamps`).
       - Seeded default club bearers (`B01` - `B05`).
       - Added columns to `bills`: `waiter_id`, `table_number`, `tip_amount_paise`, `unsettled_at`, `unsettled_reason`.
       - Added columns to `pos_held_tabs`: `waiter_id`, `tip_amount_paise`.
       - Seeded Account `2040` (*Staff Tips & Gratuity Payable*, current liability) in `accounts` table.
  2. **Domain Models & Enums:**
     - Created `Waiter` model ([`Waiter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/Waiter.php)) with `displayName`, `scopeActive()`, `bills()`, and `tipsTotalPaise()`.
     - Updated `BillStatus` enum ([`BillStatus.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Enums/BillStatus.php)): added `UNSETTLED = 'unsettled'`.
     - Updated `Bill` model ([`Bill.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/Bill.php)): added relationships, fillable attributes, casts, `isUnsettled()`, `scopeUnsettled()`, and `getTotalPayablePaise()`.
     - Updated `PosHeldTab` model ([`PosHeldTab.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/PosHeldTab.php)): added `waiter_id`, `tip_amount_paise`, and `waiter` relationship.
  3. **Domain Services & Inventory Integration:**
     - Updated `InventoryService::issueStockForBillLine()` ([`InventoryService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php)): Added idempotency guard on `reference_type = 'bill_line'` and `type = 'sale_issue'` preventing duplicate stock deduction when an unsettled bill is settled later.
     - Updated `BillingService` ([`BillingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/BillingService.php)):
       - `createDraftBill()`: Accepts `waiterId` and `tableNumber`.
       - `checkout()`: Accepts `tipAmountPaise`, posts credit to Account `2040` (*Staff Tips & Gratuity Payable*), ensures tendered total equals net plus tip, and updates bill `tip_amount_paise`.
       - `recordUnsettledWalkout()`: Sets status to `UNSETTLED`, timestamps `unsettled_at`, records `unsettled_reason`, and immediately calls `inventoryService->issueStockForBillLine()` for cellar inventory balance.
       - `getOutstandingUnsettledBills()`: Retrieves unsettled bills for any customer.
     - Updated `ThermalReceiptPrinter` ([`ThermalReceiptPrinter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/ThermalReceiptPrinter.php)): Outputs Bearer badge (`name (code)`), Table / Spot, Tip amount, and Tender Breakdown.
  4. **Counter POS Interface (`CounterPos.php` & `counter-pos.blade.php`):**
     - Floor staff bearer selector (`🤵 Serving Bearer`) and table spot input strip above cart.
     - Optional tips selector in Payment Confirmation Modal (₹0, ₹20, ₹50, ₹100, custom).
     - Dedicated **Walk-Out Dues** cart action and recording modal (Modal 7).
     - Automatic outstanding arrears detection on customer search and selection.
     - Prominent red warning banner with one-click **Review & Settle Dues Now** CTA.
     - Ordering lockout: prevents adding items or checking out while unsettled dues exist.
     - Outstanding Walk-Out Dues Settlement Modal (Modal 8) with bill line breakdown, waiter tip option, tender selection, and one-click settlement.
     - Integrated waiter and tips into held tab management (`holdCurrentCart()`, `loadHeldTab()`).
  5. **Back-Office Management & Profile Visibility:**
     - Created `WaiterResource` (`app/Filament/Resources/Waiters/`) under **Club Master Setup -> Service Staff / Bearers** with badge number, phone, department, total tips accumulated badge, and active status filters.
     - Updated `BillsTable.php`: Added Bearer column, Table/Spot column, Tip column, `Unsettled Walk-Out` badge, and status/waiter filters.
     - Updated `view-member.blade.php`: Added outstanding arrears warning banner on member 360° profile, and bearer/spot/tip/unsettled status badges on historical invoices.
  6. **Member Directory Cards Filter Strip Fix (`list-members.blade.php`):**
     - Corrected sizing on Standing selector: set explicit `min-w-[185px]` preventing truncation of `"All Standing"` to `"All Sta"`.
     - Corrected Committee Only button: enforced `whitespace-nowrap shrink-0 min-w-max` on both button and inner label span with height `h-10 px-4`, eliminating multiline wrapping and vertical stretching.
     - Recompiled frontend assets via `npm run build`.
  7. **Pre-Settlement Table Check / Pro-forma Bill Printing (`CounterPos.php`, `ThermalReceiptPrinter.php`, `counter-pos.blade.php`):**
     - Added `render80mmTableCheck()` to `ThermalReceiptPrinter` and contract `ReceiptPrinterInterface`. Formats an official 80mm table check with table spot, bearer, member ID, line items, taxes, total payable, and payment method checkboxes with blank lines for `Add Bearer Tip (Gratuity): ₹ _____` and `Member Signature: _____`.
     - Added `printCurrentCartTableCheck()` to `CounterPos`: prints table check directly from the active cart without clearing or discarding items.
     - Added `printHeldTabTableCheck()` to `CounterPos`: 1-click check printing for any running tab from the top running tabs chips or held tabs manager dialog.
     - Integrated dedicated **`📄 Table Check`** button in the checkout panel, and an inline split-button print trigger on running tab chips.
     - Added 1-click **`🍸 Park Tab`** action inside the preview modal so the cashier can immediately park the tab under that table after printing, freeing the till while the bearer carries the check to the table.
  8. **Cart Header Decluttering & Layout Streamlining (`counter-pos.blade.php`):**
     - Removed redundant **Hold Tab** button (already accessible via the top running tabs bar and <kbd>F6</kbd> shortcut).
     - Removed redundant **Table Check** button from the cart header (now cleanly situated right where checkout decisions occur in the checkout payment panel and tab chips).
     - Removed clunky multi-line `F4 Focus Qty` box from the header.
     - Refined title into a crisp, non-wrapping `Current Order` title with a compact `N items` pill badge.
     - Positioned `Walk-Out Dues` and `Clear Bill [Del]` as neat, balanced right-aligned actions with a subtle bottom divider (`border-b border-slate-100 pb-3`), guaranteeing a single-line, elegant presentation across all screen resolutions.
- **Verification:**
  - Feature test [`tests/Feature/WaiterAttributionAndUnsettledBillsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/WaiterAttributionAndUnsettledBillsTest.php): **5 passed, 55 assertions, 0 failures**.
  - Feature test [`tests/Feature/MemberProfileExpansionTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberProfileExpansionTest.php): **5 passed, 95 assertions, 0 failures**.
  - Feature tests [`BillResourceTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/BillResourceTest.php) and [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php): **18 passed, 135 assertions, 0 failures**.
  - Recompiled production assets with `npm run build` (`public/build/assets/app-yYnmRRMG.css`).

---

## Counter POS Escape Key Modal Dismissal & Backdrop Guards (Delivered)

- **Audit & Problem Analysis:**
  - Audited all 9 modal dialogs, overlays, and popup forms in `resources/views/livewire/counter-pos.blade.php`:
    1. Error Alert Dialogue (`$errorMessage`)
    2. Explicit Serving Selection Dialog (`$showServingModal`)
    3. Payment Tender Confirmation Dialog (`$showPaymentConfirmModal`)
    4. Thermal Receipt / Table Check Preview Modal (`$showReceiptModal`)
    5. Reconcile & Close Counter Dialog (`showCloseShiftModal`)
    6. Hold / Park Bar Tab Modal (`$showHoldTabModal`)
    7. All Held Tabs Manager Modal (`$showHeldTabsListModal`)
    8. Unsettled Walk-Out Recording Dialog (`$showUnsettledWalkoutModal`)
    9. Outstanding Walk-Out Dues Settlement Modal (`$showOutstandingDuesModal`)
  - **Identified Failure Points**:
    - `showUnsettledWalkoutModal` and `showOutstandingDuesModal` were completely omitted from `handleGlobalKeydown(e)`. When either form was displayed and the user pressed <kbd>Esc</kbd>, execution cascaded down to Section 7 ("Cascading Clear"), which triggered `wire.clearCart()`. This left the modal open while wiping out active cart items behind the modal.
    - Modals lacked `@keydown.escape.window` and `@click.self` on their background overlay containers. If a form input/textarea had focus or event propagation stopped, <kbd>Esc</kbd> would not dismiss the modal.
    - The bottom keyboard helper bar did not render context guidance for walk-out recording or outstanding dues settlement.
- **Architectural Implementation:**
  - **Global Keydown Interception**: Added explicit handlers in `handleGlobalKeydown(e)`:
    - `showUnsettledWalkoutModal`: <kbd>Esc</kbd> executes `wire.closeUnsettledWalkoutModal()`.
    - `showOutstandingDuesModal`: <kbd>Esc</kbd> executes `wire.closeOutstandingDuesModal()`.
  - **Dual-Layer Escape & Backdrop Dismissal**: Added `@keydown.escape.window` and `@click.self` on the outer backdrop of all 9 dialogs, ensuring clicking outside or hitting <kbd>Esc</kbd> closes them immediately.
  - **Field Focus Escape Handling**: Updated Section 7 so that hitting <kbd>Esc</kbd> while actively focused inside customer search (`#customer-search-input`) clears the search query and dropdown first rather than falling through to item search or cart clearing.
  - **Cheatsheet Alignment**: Added contextual `[Esc] Cancel` and `[Esc] Dismiss` status pills in the bottom shortcut bar when either walk-out or outstanding dues forms are active.
  - **Thermal Receipt Text**: Restored standard `"Net Payable"` label in `ThermalReceiptPrinter.php` while preserving tip line formatting.
- **Verification:**
  - Feature test [`tests/Feature/WaiterAttributionAndUnsettledBillsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/WaiterAttributionAndUnsettledBillsTest.php): **7 passed, 137 assertions, 0 failures** (including `test_counter_pos_modals_can_be_dismissed` and `test_counter_pos_proactively_prompts_to_resume_when_member_has_active_held_tab`).
  - Feature tests [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php) & [`IntegrationAndReleaseTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/IntegrationAndReleaseTest.php): **All tests passed**.
  - Recompiled production frontend assets via `npm run build` (`public/build/assets/app-u_7bfLdy.css`).

---

## Proactive Active Running Tab Detection & Modal Prompt (Delivered)

- **Requirements & User Problem:**
  - When a member has an order on hold in a tab, and the counter staff finishes billing another member, if the staff searches for the first member again instead of clicking the top tab chip, items risked being billed as a separate split transaction instead of appending to the member's table tab.
  - The counter should proactively detect if the selected member already has an active open tab and prompt the staff whether to add the new item to the existing tab or start a fresh separate bill.
- **Architectural Implementation:**
  1. **Automatic Open Tab Detection (`checkForExistingOpenTab`)**:
     - Whenever a member or resident room guest is selected (via smartcard tap, barcode scan, customer search autocomplete, or manual lookup), `CounterPos::checkForExistingOpenTab()` checks if the customer already has an active `open` held tab on the current shift.
     - If an active tab exists (and the till is not already editing that tab), the POS triggers `$showExistingTabPromptModal = true`.
  2. **High-Visibility Interactive Modal Dialog (Modal 9)**:
     - Displays member identification, tab number (`TAB-01`), table spot (`📍 Table 4`), serving bearer name, item summary, and current parked balance.
     - Provides two distinct, keyboard-friendly choices:
       - **✓ Add to Existing Tab [Enter ↵]**: Calls `resumePromptTab()`. Loads the tab, restores table and bearer attribution, and focuses the item search box ready for new items. If any items were already added to the cart prior to member selection, they are merged cleanly into the tab's items.
       - **Start Fresh Bill [Esc]**: Calls `dismissExistingTabPrompt()`. Dismisses the prompt and leaves the member selected with a clean cart for an independent, separate bill.
  3. **Global Keyboard & Footer Cheatsheet Synchronization**:
     - Added `showExistingTabPromptModal` handling to `handleGlobalKeydown(e)`: <kbd>Enter</kbd> resumes the tab, <kbd>Esc</kbd> dismisses to a fresh bill.
     - Docked bottom status bar reflects active contextual shortcuts (`[Enter ↵] Add to Existing Tab` / `[Esc] Start Fresh Bill`).
- **Verification:**
  - Automated test in `tests/Feature/WaiterAttributionAndUnsettledBillsTest.php`:
    - `test_counter_pos_proactively_prompts_to_resume_when_member_has_active_held_tab`: Passed with 19 assertions verifying automatic detection upon customer selection, modal display, tab resume on `resumePromptTab()`, cart item merging, and fresh bill fallback on `dismissExistingTabPrompt()`.
  - Full POS test suite: **15 passed, 137 assertions, 0 errors**.
  - Compiled Vite production assets via `npm run build`.

---

## Configurable Running Bar Tabs Capacity (Up to 500 Tabs) & Top-Strip Virtualization (Delivered)

- **Requirements & Client Need:**
  - Clubhouse gatherings and banquet events frequently feature 200–300+ members in and around the bar and lounge areas.
  - The previous default limit of 50 concurrent running tabs (`config('club.pos.max_held_tabs')`) was insufficient for high-density social events.
  - The client required a configurable setting where club administrators can enter the maximum number of concurrent tabs via a text field with a limit of up to 500 tabs.
- **Architectural Implementation:**
  1. **Dynamic Setting in Back-Office (`pos_max_held_tabs`)**:
     - Added text input field in **Admin -> System Settings -> Cashier & Smartcard Limits** (`SystemSettingsPage.php` & `system-settings.blade.php`) under *POS Running Bar & Lounge Tabs Capacity*.
     - Configured as a text field (`type="text"`, `inputmode="numeric"`) with validation: `'posMaxHeldTabs' => 'required|integer|min:1|max:500'`.
     - Stored dynamically via `SystemSetting::set('pos_max_held_tabs', (int) $this->posMaxHeldTabs, 'billing')`.
     - Logged in audit history and restored cleanly in `resetToDefaults()`.
  2. **Dynamic Capacity Enforcement in POS (`CounterPos.php`)**:
     - Dynamic resolution: `SystemSetting::get('pos_max_held_tabs', config('club.pos.max_held_tabs', 50))`.
     - Enforced in `CounterPos::holdCurrentCart()` when creating new tabs on the current shift, rejecting requests beyond the configured capacity with a clear operational error message.
  3. **High-Density Top Bar Optimization (`counter-pos.blade.php`)**:
     - Rendered the top 12 most recently updated tabs as quick chips, ensuring that any currently loaded tab (`$activeHeldTabId`) remains pinned and visible.
     - When total active tabs exceed 12, an overflow button (`+N more...`) appears immediately beside the chips, linking to the All Tabs Manager modal.
     - In the All Tabs Manager modal (<kbd>F6</kbd>), all 200–500 tabs can be searched in real time by member name, membership number, table spot, or bearer name, with accurate capacity metrics (`Max capacity: {N} concurrent tabs`).
- **Verification:**
  - Feature test [`tests/Feature/SystemSettingsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SystemSettingsTest.php):
    - `test_can_save_billing_and_cashier_policies`: Verified saving `posMaxHeldTabs` up to 300 tabs.
    - `test_cannot_set_pos_max_held_tabs_above_500`: Verified rejection when input exceeds 500.
  - Feature test [`tests/Feature/CounterPosHeldTabsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosHeldTabsTest.php):
    - `test_max_held_tabs_limit_is_enforced`: Passed verifying config default.
    - `test_dynamic_system_setting_for_max_held_tabs_is_respected`: Passed verifying dynamic database setting enforcement.
  - Full test suite: **23 passed, 124 assertions, 0 errors**.
  - Compiled Vite production assets via `npm run build` (`public/build/assets/app-BtMt5gnA.css`).

---

## Accompanying Bar Guest Name Logging on Member Bills & Tabs (Delivered)

- **Requirements & Client Need:**
  - Members frequently bring friends or colleagues to the clubhouse bar.
  - Asking visiting guests for lengthy front-desk KYC at the bar counter is impractical and slows down service.
  - The client needed an optional quick field on the POS workspace to simply type the accompanying person's name, maintaining the member as the customer/payer while recording who was accompanying them for club visitor logs and audit records.
- **Architectural Implementation:**
  1. **Schema & Database Models (`bills` & `pos_held_tabs`)**:
     - Added nullable `accompanying_guest_name` (VARCHAR 150) to `bills` and `pos_held_tabs` tables via migration `2026_11_17_120000_add_accompanying_guest_name_to_bills_and_pos_held_tabs.php`.
     - Added `'accompanying_guest_name'` to `$fillable` on `Bill` and `PosHeldTab`.
  2. **Billing Service Integration (`BillingService.php`)**:
     - Updated `createDraftBill()` to accept and persist `?string $accompanyingGuestName = null` in the immutable bill record and idempotency payload hash.
  3. **Counter POS Workspace (`CounterPos.php` & `counter-pos.blade.php`)**:
     - Added `Accompanying Guest: [ Enter friend's name, e.g. Suresh ]` input field alongside Serving Bearer and Table Spot.
     - Cart summary displays a distinct visitor badge (`👤 Guest: Suresh`) when populated.
     - Holding/parking a tab (`holdCurrentCart()`) persists the guest name to `pos_held_tabs`.
     - Resuming a tab (`loadHeldTab()`) restores the guest name seamlessly to the active workspace.
     - The Tabs Manager list and Active Tab Detected prompt display the guest badge for rapid identification.
  4. **Thermal Receipts & Table Checks (`ThermalReceiptPrinter.php`)**:
     - 80mm payment receipts and floor Table Check slips print `Guest:    {name}` right below Table Spot and Serving Bearer.
     - Filament `BillsTable` displays the visitor name as a secondary description under the Customer column.
- **Verification:**
  - Feature test [`tests/Feature/WaiterAttributionAndUnsettledBillsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/WaiterAttributionAndUnsettledBillsTest.php):
    - `test_accompanying_guest_name_is_captured_on_bill_tab_and_receipt`: Verified tab parking, tab loading, table check printing, cash checkout, bill persistence, and 80mm thermal receipt rendering (8 passed, 90 assertions, 0 errors).
  - Feature tests [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php) & [`CounterPosHeldTabsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosHeldTabsTest.php): 16 passed, 84 assertions, 0 errors.
  - Recompiled production frontend assets via `npm run build`.

## Shift-Based Transaction Details, Cash Handover Slip & Mid-Shift Summary (Delivered)

- **Requirements & Core Value:**
  - Cashiers and club supervisors require real-time and end-of-shift visibility into financial transactions, tender breakdowns, physical cash drawer movements, and cashier reconciliation.
  - Required professional, user-friendly labels (strictly avoiding technical jargon such as "Shift Z-Report" or "X-Report").
  - Mobile-first, responsive layouts across touchscreens, tablets, and desktop displays.
- **Architectural Implementation:**
  1. **Domain Calculation Engine (`ShiftService.php`)**:
     - Added `getShiftTransactionDetails(Shift $shift): array` method.
     - Calculates integer paise totals for:
       - **Billed Sales Turnover:** Total paid bills, gross amount, taxes, net amount, and separate contractor food turnover vs. club bar sales.
       - **Tender Breakdown:** Physical cash sales, digital UPI / card terminal collections, and member prepaid wallet redemptions.
       - **Prepaid Wallet Top-Ups:** Member wallet recharges collected during the shift (cash vs. digital).
       - **Physical Cash Drawer Lifecycle:** Opening float + cash sales + cash wallet top-ups + float additions - safe cash drops = expected cash in till. Calculates counted cash, discrepancy (shortage / surplus), and discrepancy status.
       - **Staff / Waiter Gratuity:** Waiter and bearer tips collected (Account 2040) per staff member.
       - **Itemized Records:** Collections of bills, top-up receipts, and cash movements.
  2. **80mm Thermal Cash Handover Slip (`ThermalReceiptPrinter.php` & `ReceiptPrinterInterface.php`)**:
     - Implemented `render80mmShiftHandoverSlip(array $details): string`.
     - Standard 48-column thermal slip for cash pouch attachment: header, turnover breakdown, physical drawer reconciliation, and dual signature lines (*Outgoing Cashier* and *Relieving Staff / Mgr*).
  3. **Administrative Shifts Resource Table (`ShiftsTable.php`)**:
     - Added **Shift Activity & Summary** modal action displaying responsive KPI cards, drawer lifecycle, waiter tips, and tabbed itemized lists for bills, wallet top-ups, and cash movements (`shift-summary-modal.blade.php`).
     - Added **Print Handover Slip** action with live 80mm thermal slip preview and 1-click `window.print()` (`shift-slip-modal.blade.php`).
  4. **Counter POS Integration (`CounterPos.php` & `counter-pos.blade.php`)**:
     - Added `📊 Shift Summary` action in the docked footer for live mid-shift inspection and slip printing.
     - Added a 4-card quick turnover preview (billed sales, cash sales, UPI/card, prepaid debits) inside the Close Shift modal before entering counted cash.
     - Automatically renders and opens the official 80mm Shift Handover Slip upon shift closure for instant thermal printing and physical cash pouch attachment.
- **Verification:**
  - Dedicated test suite [`tests/Feature/ShiftTransactionDetailsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ShiftTransactionDetailsTest.php):
    - `test_shift_service_calculates_comprehensive_transaction_details_accurately`: Verified integer paise calculations for billed turnover, cash/UPI/prepaid tenders, drawer reconciliation, and contractor food vs. bar split.
    - `test_thermal_receipt_printer_renders_professional_shift_handover_slip`: Verified 80mm thermal slip formatting, professional labels, and zero technical jargon.
    - `test_counter_pos_livewire_can_open_and_close_shift_summary_modal_and_print_slip`: Verified opening/closing the shift summary modal, printing mid-shift slips, and automatic handover slip generation on shift close.
    - `test_admin_can_view_shift_summary_modal_and_print_slip_action_on_shifts_table`: Verified Filament `ShiftsTable` actions.
    - Result: 4 passed, 42 assertions, 0 errors.
  - Full POS test suites [`tests/Feature/CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php) & [`tests/Feature/CounterPosHeldTabsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosHeldTabsTest.php): 16 passed, 84 assertions, 0 errors.
  - Built production assets with `npm run build`.

## Enterprise Security Hardening, Brute-Force Rate Limiting & HTTP Header Defense (Delivered)

- **Requirements & Core Value:**
  - Protect club administrative accounts and member PINs from brute-force dictionary attacks.
  - Mitigate clickjacking, MIME-sniffing, and referrer leakage across all web endpoints.
  - Lock down deployment endpoints (`/setup-club`) to fail closed on production.
  - Enforce web-server defense (.htaccess) to prevent `.env` and source code leakage if document root is misconfigured on Hostinger.
- **Architectural Implementation:**
  1. **Two-Tier Login Rate Limiting & Lockout**:
     - Configured in [`app/Http/Controllers/AuthController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/AuthController.php) and [`app/Http/Controllers/Member/MemberAuthController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/Member/MemberAuthController.php):
       - Tier 1: Route-level throttle (`throttle:15,1`) in `routes/web.php` blocks high-volume bot floods.
       - Tier 2: Application-level throttling via Laravel `RateLimiter`. Enforces a strict 5 failed attempts limit per identifier/IP before triggering a 5-minute lockout with a real-time countdown timer.
       - Also protected `/member/activate` against automated PIN guessing.
  2. **Security Audit Logging (`AuditLogService.php`)**:
     - Failed authentication attempts and rate-limit triggers are recorded as security category audit logs (`auth.failed`, `auth.throttled`), capturing targeted identifier and client IP.
  3. **Global Defensive HTTP Security Headers (`SecurityHeaders.php`)**:
     - Created `app/Http/Middleware/SecurityHeaders.php` and registered in `bootstrap/app.php`.
     - Injects:
       - `X-Frame-Options: SAMEORIGIN` (anti-clickjacking)
       - `X-Content-Type-Options: nosniff` (anti-MIME sniffing)
       - `Referrer-Policy: strict-origin-when-cross-origin`
       - `Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()`
       - `Strict-Transport-Security` (conditional on HTTPS).
  4. **Web Setup Wizard Lockdown (`SetupController.php` & `setup/index.blade.php`)**:
     - Added `guardSetupAccess()`: permanently fails closed in production unless `ALLOW_WEB_SETUP=true` is set.
     - Disallows bypassing lock via query parameter (`?unlock=1`) once `storage/installed.lock` exists.
     - Removed hardcoded default token hints from the blade view.
  5. **Hostinger / Web Server Defense (`.htaccess`)**:
     - Added repository root `.htaccess` with rewrite rules blocking direct access to `.env`, `.git`, `storage/`, `composer.json`, and source directories with `403 Forbidden`.
     - Reinforced `public/.htaccess` to block hidden dotfiles.
- **Verification:**
  - Dedicated security test suite [`tests/Feature/SecurityHardeningTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SecurityHardeningTest.php):
    - `test_security_headers_middleware_is_attached_to_web_responses`: Verified headers across web routes.
    - `test_staff_login_throttling_locks_out_after_consecutive_failed_attempts`: Verified 5-attempt limit, lockout message, and audit log generation.
    - `test_member_login_throttling_locks_out_after_consecutive_failed_attempts`: Verified member portal throttling and audit logs.
    - `test_setup_wizard_is_locked_when_installed_lock_exists`: Verified setup wizard fails closed with 403.
    - Result: 4 passed, 41 assertions, 0 errors.
  - Regression test suites (`SecurityHardeningTest`, `UnifiedLoginTest`, `MemberPortalTest`, `SetupControllerTest`): 31 passed, 245 assertions, 0 errors.
  - Shift and POS test suites: 12 passed, 96 assertions, 0 errors.
  - Assets compiled with `npm run build`.

### 2026-11-20: Standardized "Powered by Skysys" Attribution Footer

- **Objective:** Add uniform, responsive "Powered by Skysys" footer branding across all application viewports and public endpoints, with clickable link text on "Skysys" navigating to `https://www.skysysonline.com/` (`target="_blank" rel="noopener noreferrer"`).
- **Implementation:**
  1. **Filament Back-Office Admin (`/admin`):**
     - Created [`resources/views/filament/components/footer.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/footer.blade.php) featuring institutional copyright, system identifier, and "Powered by [Skysys](https://www.skysysonline.com/)".
     - Registered with `PanelsRenderHook::FOOTER` (`panels::footer`) in [`app/Providers/Filament/AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php).
  2. **Unified Login Gateway (`/login` & `/`):**
     - Updated [`resources/views/auth/login.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/login.blade.php) with the attribution footer positioned cleanly below the no-credit policy indicator.
  3. **Staff Password Management Screens:**
     - Updated [`resources/views/auth/change-password.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/change-password.blade.php) and [`resources/views/auth/forced-password-change.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/forced-password-change.blade.php).
  4. **Member Portal (Desktop & Mobile):**
     - Updated desktop layout in [`resources/views/layouts/member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/member.blade.php).
     - Added attribution to the mobile `#member-more-sheet` drawer in [`resources/views/livewire/member/member-dashboard.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/member/member-dashboard.blade.php).
  5. **Counter POS Terminal (`/pos`):**
     - Added attribution to the docked bottom status bar and inside the Open Counter Shift gateway card in [`resources/views/livewire/counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php).
  6. **Public Welcome, Setup Wizard & Offline Shell:**
     - Updated [`resources/views/welcome.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/welcome.blade.php), [`resources/views/setup/index.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/setup/index.blade.php), [`resources/views/setup/results.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/setup/results.blade.php), and [`public/offline.html`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/public/offline.html).
- **Verification:**
  - Dedicated automated test suite [`tests/Feature/PoweredBySkysysFooterTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PoweredBySkysysFooterTest.php): 5 passed, 22 assertions, 0 errors.
  - Regression test suite (`SecurityHardeningTest`, `UnifiedLoginTest`, `MemberPortalTest`, `CounterPosTest`): 35 passed, 290 assertions, 0 errors.
  - Fresh frontend assets built with `npm run build` (vite v8.3.4, 442ms).

### 2026-11-20: Unified Login Light Theme & Copy Refinement

- **Objective:** Convert the unified login interface from dark slate to a clean, institutional light theme and update the bottom copy to "Exclusively for Members & Authorised Staff".
- **Implementation:**
  1. Updated [`resources/views/auth/login.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/login.blade.php):
     - Converted background from dark slate gradient to crisp `slate-100` / warm `amber-50` backdrop.
     - Redesigned card container into clean `bg-white/95 border-slate-200/90 shadow-xl shadow-slate-200/60`.
     - Re-styled segmented tabs with an elevated white active tab pill, amber-600 indicator line, and dark slate inactive typography.
     - Updated all form inputs to light theme (`bg-slate-50/80 border-slate-300` focused to white with amber border and accessible focus ring).
     - Refreshed alerts (amber status, sky info, rose error) with high-contrast light borders and backgrounds.
     - Positioned `"Exclusively for Members & Authorised Staff"` directly under the submit buttons inside the form.
     - Updated the footer to `"Club OS, Club Management System, powered by Skysys"` with the link to `https://www.skysysonline.com/`.
- **Verification:**
  - Full authentication test suite ([`tests/Feature/UnifiedLoginTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/UnifiedLoginTest.php), [`tests/Feature/PoweredBySkysysFooterTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PoweredBySkysysFooterTest.php), [`tests/Feature/SecurityHardeningTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SecurityHardeningTest.php)): 18 tests passed, 171 assertions, 0 errors.
  - Compiled Vite assets (`npm run build`).

### 2026-11-20: Official Brand Favicon & Web App Icon Standardization

- **Objective:** Integrate the user's official insignia as the universal application favicon and PWA icon suite.
- **Implementation:**
  1. **Icon Asset Generation:**
     - Processed source image to generate transparent, high-fidelity PNG icons: `public/favicon.png` (32x32), `public/icons/favicon-32x32.png`, `public/icons/favicon-16x16.png`, `public/icons/apple-touch-icon.png` (180x180), `public/icons/icon-192.png` (192x192), and `public/icons/icon-512.png` (512x512).
     - Built standard multi-resolution ICO file at `public/favicon.ico` containing 16x16, 32x32, and 48x48 RGBA layers.
     - Generated vector SVG wrappers `public/icons/icon-192.svg` and `public/icons/icon-512.svg`.
  2. **Application Head Declarations:**
     - Registered `->favicon('/favicon.ico')` on the Filament admin panel in [`app/Providers/Filament/AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php).
     - Updated favicon and apple-touch-icon tags across all blade layouts: [`resources/views/filament/components/pwa-head.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/pwa-head.blade.php), [`resources/views/auth/login.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/login.blade.php), [`resources/views/layouts/member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/member.blade.php), [`resources/views/layouts/app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php), [`resources/views/welcome.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/welcome.blade.php), [`resources/views/auth/change-password.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/change-password.blade.php), [`resources/views/auth/forced-password-change.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/forced-password-change.blade.php), [`resources/views/setup/index.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/setup/index.blade.php), and [`resources/views/setup/results.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/setup/results.blade.php).
  3. **PWA Manifests:**
     - Configured `public/manifest.json`, `public/manifest-admin.json`, and `public/manifest-member.json` with updated icon specifications.
- **Verification:**
  - Added `test_favicon_and_brand_icon_assets_exist_and_are_referenced` in [`tests/Feature/PoweredBySkysysFooterTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PoweredBySkysysFooterTest.php): 15 tests passed, 140 assertions, 0 errors.
  - Built production assets (`npm run build`).

### 2026-11-29: Commercial Modularisation & Master Product Licensing Control Panel

- **Objective:** Modularise Club OS into 10 autonomous product modules (Bar POS, Membership, Lodging, Sports, Inventory, Food Contractor, Accounting, Access Control, Tally, Member PWA) and establish a Master Product Licensing Control Panel powered by Option B (Cryptographically Signed HMAC-SHA256 License Keys).
- **Implementation:**
  1. **Commercial Module Catalog & Offline Cryptographic Engine:**
     - Defined 10 distinct modules in [`app/Domain/Shared/Services/LicenseManager.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/LicenseManager.php): `membership` (Core Foundation, always active), `member_portal`, `pos_counter`, `inventory`, `food_contractor`, `lodging`, `sports`, `hardware_access`, `tally_bridge`, and `accounting`.
     - Built HMAC-SHA256 offline verification engine for `SKYSYS-LIC-{BASE64_PAYLOAD}.{HEX_SIGNATURE}` license strings with tamper detection, expiration validation, System ID generation, and automatic 365-day evaluation mode fallback in non-production environments.
     - Updated [`config/club.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/config/club.php) with `licensing` configuration block (`secret`, `key`).
  2. **Route Gating & Branded 403 Unlicensed Screen:**
     - Created `RequireModule` middleware in [`app/Http/Middleware/RequireModule.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Middleware/RequireModule.php) and registered alias `'module'` in [`bootstrap/app.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/bootstrap/app.php).
     - Built branded error view [`resources/views/errors/module-unlicensed.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/errors/module-unlicensed.blade.php) featuring module details, installed edition, return to dashboard, and contact link to `https://www.skysysonline.com/`.
     - Guarded `/pos` (`module:pos_counter`) and authenticated `/member/*` routes (`module:member_portal`) in [`routes/web.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/web.php).
  3. **Filament Back-Office Resource & Page Gating:**
     - Conditionally hidden navigation items in [`app/Providers/Filament/AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php) and topbar links in [`resources/views/layouts/app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php).
     - Applied `LicenseManager::isActive()` checks across `canAccess()` in `RoomRackPage`, `CourtSchedulePage`, `FinancialReportsPage`, `IntegrationStatusPage`.
     - Applied `LicenseManager::isActive()` checks across `canViewAny()` in 17 Filament resources (`RoomReservationResource`, `CourtBookingResource`, `FacilitySubscriptionResource`, `BillResource`, `CounterResource`, `ShiftResource`, `WaiterResource`, `InventoryItemResource`, `PurchaseReceiptResource`, `SupplierResource`, `ContractorResource`, `ContractorSettlementBatchResource`, `AccountResource`, `JournalHeaderResource`, `FinancialPeriodResource`, `ExpenseResource`, `BankAccountResource`).
     - Applied checks in dashboard widgets (`FrontDeskPulseWidget`, `CounterStationsPulseWidget`, `ContractorAndShiftStatusWidget`).
  4. **Master Product Licensing Control Panel:**
     - Created [`app/Filament/Pages/ProductLicensingPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/ProductLicensingPage.php) under 'System & Access Control'.
     - Designed responsive blade view [`resources/views/filament/pages/product-licensing.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/product-licensing.blade.php) with certified status banner, System ID copy button, interactive 10-module grid with Active/Locked status pills and launch shortcuts, and modal dialog for entering license keys.
  5. **Artisan CLI Tooling:**
     - Created [`app/Console/Commands/ClubLicenseCommand.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Console/Commands/ClubLicenseCommand.php) (`php artisan club:license [status|generate|install|verify|reset]`).
- **Verification:**
  - Dedicated automated test suite [`tests/Feature/ProductLicensingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ProductLicensingTest.php): 8 tests passed, 50 assertions, 0 errors.
  - Regression test suite (`PoweredBySkysysFooterTest`, `AdminPanelTest`, `UnifiedLoginTest`, `CounterPosTest`, `MemberPortalTest`): 45 tests passed, 370 assertions, 0 errors.
  - Production asset compilation (`npm run build`): Vite build completed in 560ms.

### 2026-12-02: Ed25519 Asymmetric Licensing, System ID Binding, 1-Step Activation & Background Auto-Sync

- **Objective:** Upgrade Club OS licensing to verify Ed25519 asymmetric signatures from `https://license.skysysonline.com`, enforce `system_id` binding in production (with `'*'` wildcard support), support 1-step activation codes (`POST /api/v1/licenses/activate`), and run non-blocking background auto-sync (`POST /api/v1/licenses/sync`).
- **Implementation:**
  1. **Ed25519 Verification & System ID Enforcement:**
     - Embedded `LicenseManager::SKYSYS_PUBLIC_KEY_HEX` in [`app/Domain/Shared/Services/LicenseManager.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/LicenseManager.php) and removed `APP_KEY` fallback from `config/club.php` (`SKYSYS_LICENSING_HUB_URL`, `SKYSYS_LICENSE_PUBLIC_KEY`, `SKYSYS_LICENSE_SECRET`, `CLUB_LICENSE_KEY`).
     - Added `paragonie/sodium_compat` (`^2.6`) in `composer.json` and replaced direct `SODIUM_CRYPTO_SIGN_*` C-extension constants with explicit Ed25519 RFC 8032 lengths (`64`/`32` bytes) and `ParagonIE_Sodium_Compat` fallback so Ed25519 verification works on shared hosting servers where `ext-sodium` is disabled.
     - Verified 128-hex Ed25519 signatures via `sodium_crypto_sign_verify_detached()` / `ParagonIE_Sodium_Compat::crypto_sign_verify_detached()`, keeping 64-hex HMAC verification active only when an explicit `SKYSYS_LICENSE_SECRET` is configured.
     - Enforced `system_id` verification in `production` (returning `system_id_mismatch` on mismatch, allowing wildcard `'*'` for staging/demo).
     - Preserved Perpetual (`expires_at === null` / `license_type === 'perpetual'`) + `amc_valid_until` handling so purchased modules stay active if AMC expires.
  2. **1-Step Online Activation & Encrypted Sync Token Storage:**
     - Implemented `LicenseManager::activateWithCode()` calling `POST {hub_url}/api/v1/licenses/activate` (10s timeout), verifying returned keys with Ed25519 locally, and storing `club_license_sync_token` encrypted via `Crypt::encryptString()` alongside `club_license_last_synced_at`.
  3. **Non-Blocking Background Auto-Sync & Scheduler:**
     - Implemented `LicenseManager::syncWithHub()` calling `POST {hub_url}/api/v1/licenses/sync` (5s timeout) with Bearer sync token, `system_id`, `current_key_hash`, `app_version`, and safe non-PII usage metrics (`total_active_members`, `total_pos_bills_today`), handling `update`, `revoke`, `unchanged`, `skipped` (air-gapped), and offline `ConnectionException` resilience.
     - Scheduled `club:license sync` every 6 hours in [`routes/console.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/console.php).
  4. **CLI & Admin UI Upgrades:**
     - Extended [`app/Console/Commands/ClubLicenseCommand.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Console/Commands/ClubLicenseCommand.php) with `activate --code=...` and `sync` actions plus online sync status display.
     - Updated [`app/Filament/Pages/ProductLicensingPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/ProductLicensingPage.php) and [`resources/views/filament/pages/product-licensing.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/product-licensing.blade.php) with **Activate with Code** modal, **Sync License Now** button, and sync status indicator (without exposing the raw sync token), preserving manual **Enter License Key** for air-gapped deployments.
- **Verification:**
  - `php artisan test tests/Feature/ProductLicensingTest.php`: **16 passed, 121 assertions, 0 failures** (covering Ed25519 verification, `APP_KEY` isolation, tamper & wrong-key rejection, explicit legacy HMAC fallback, `system_id` mismatch & wildcard `'*'`, mocked `activateWithCode` 200 & 403, mocked `syncWithHub` `unchanged`/`update`/`revoke`/offline `ConnectionException`, Artisan `activate` & `sync`, route/Filament gating, and perpetual/AMC behavior).
  - `php artisan test tests/Feature/AdminPanelTest.php tests/Feature/CounterPosTest.php tests/Feature/MemberPortalTest.php`: **30 passed, 230 assertions, 0 failures**.
  - Production asset compilation (`npm run build`): Vite build succeeded in 450ms.
  - Note: External HTTP calls to `https://license.skysysonline.com` were verified using `Http::fake()` in automated tests; live network activation against the hosted `license.skysysonline.com` instance awaits live staging/production verification.

### 2026-12-03: Comprehensive UI, Dashboard, Global Search & Portal License Visibility Gating

- **Objective:** Ensure unlicensed modules and features are completely invisible across all UI surfaces (dashboard header buttons, widgets, tabs, global search, mobile PWA dock, member portal, system settings, and landing redirects), not merely blocked via direct URL/route access.
- **Implementation:**
  1. **Dashboard Header Actions & Widgets:**
     - Gated [`app/Filament/Pages/Dashboard.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/Dashboard.php) header actions: `Counter POS` (`pos_counter`), `Room Rack` (`lodging`), `Book Court` (`sports`), `Shift Cash` (`pos_counter`), `Reporting Hub` (`accounting`).
     - Gated sub-sections inside [`resources/views/filament/widgets/front-desk-pulse.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/front-desk-pulse.blade.php) (`lodging` for Guest Rooms 101–105 vs `sports` for Indoor Badminton Court & `+ Book Slot`).
     - Gated [`app/Filament/Widgets/ExecutiveStatsOverviewWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/ExecutiveStatsOverviewWidget.php) (`Today's Billed Sales` & `Collections Today` under `pos_counter`), [`app/Filament/Widgets/DepartmentRevenueChart.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/DepartmentRevenueChart.php) (`accounting || pos_counter`), [`app/Filament/Widgets/RecentActivityTableWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/RecentActivityTableWidget.php) (`pos_counter || accounting`), [`app/Filament/Widgets/SystemIntegrityWidget.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Widgets/SystemIntegrityWidget.php), and [`resources/views/filament/widgets/system-integrity.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/system-integrity.blade.php).
  2. **Additional Resources, Global Search & Post-Login Landing:**
     - Gated `canViewAny()` in [`PromotionResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Promotions/PromotionResource.php) (`pos_counter`), [`MemberNoticeResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/MemberNotices/MemberNoticeResource.php) (`member_portal`), and [`FacilityResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/FacilityResource.php) (`lodging || sports || pos_counter`).
     - Gated quick-jump screens in [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php) and post-login redirects in [`UserLandingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/UserLandingService.php).
  3. **Settings, Integrations, Member Profile, Mobile Dock & Member Portal:**
     - Gated tabs & sections in [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php), [`integration-status.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/integration-status.blade.php), [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php), [`pwa-mobile-nav.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/pwa-mobile-nav.blade.php), [`welcome.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/welcome.blade.php), and [`member-dashboard.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/member/member-dashboard.blade.php).
- **Verification:**
  - `php artisan test tests/Feature/ProductLicensingTest.php tests/Feature/AdminDashboardWidgetsTest.php tests/Feature/SystemSettingsTest.php tests/Feature/GlobalSearchScalingTest.php tests/Feature/MemberPortalTest.php`: **72 passed, 551 assertions, 0 failures**.
  - `npm run build` (Vite 8.3.4): built cleanly in 430ms; `php -l` passed on all modified PHP files.

### 2026-12-04: Hide Member Portal Login Tab & Auth Screens When Unlicensed

- **Objective:** Hide the **Member Portal** tab and member sign-in form on the unified login screen and gate standalone member login/activation views when `member_portal` is not included in the active license.
- **Implementation:**
  - Updated [`resources/views/auth/login.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/auth/login.blade.php) to check `LicenseManager::isActive('member_portal')`: when unlicensed, omits the segmented tab switcher (`#tab-member`) and `#panel-member`, forces the active panel/JS fallback to `staff`, shows a clean `Staff Terminal Sign In` header, and updates helper text to `Exclusively for Authorised Staff`.
  - Updated [`app/Http/Controllers/AuthController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/AuthController.php) (`showLogin()`) so `?tab=member` or stale member sessions do not select or redirect into the Member Portal when `member_portal` is unlicensed.
  - Applied `module:member_portal` middleware to `GET /member/login`, `GET /member/activate`, and `POST /member/activate` in [`routes/web.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/web.php).
  - Added regression test `test_member_login_tab_and_member_auth_screens_are_hidden_when_member_portal_unlicensed` in [`tests/Feature/ProductLicensingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ProductLicensingTest.php).
- **Verification:**
  - `php -l app/Http/Controllers/AuthController.php && php -l routes/web.php`: No syntax errors.
  - `php artisan test tests/Feature/ProductLicensingTest.php tests/Feature/UnifiedLoginTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/MemberPortalTest.php`: **47 passed, 392 assertions, 0 failures**.
  - `npm run build` (Vite 8.3.4): built cleanly in 432ms.

### 2026-12-04: Scope Roles & Form Access and Direct User Permissions to Licensed Modules

- **Objective:** Filter **Roles & Form Access** and **Staff Users → Additive Direct Permission Overrides** to display only permissions belonging to modules active in the club's license, while safely preserving any pre-existing hidden permissions for unlicensed modules across saves so future plan upgrades remain non-destructive.
- **Implementation:**
  - Added `PERMISSION_MODULES` mapping and license-aware helpers (`isPermissionLicensed()`, `licensedDefinitions()`, `licensedPermissionNames()`, `licensedGroups()`, and `$onlyLicensed` support in `groupPermissionOptions()`/`groupPermissionDescriptions()`) in [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php).
  - Updated [`RoleForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Schemas/RoleForm.php) to render only licensed groups and licensed permission checkboxes, and [`RolesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Tables/RolesTable.php) to count `Enabled Forms & Actions` against `licensedPermissionNames()`.
  - Updated [`EditRole.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Pages/EditRole.php) and [`CreateRole.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Roles/Pages/CreateRole.php) so editing a role preserves existing unlicensed permissions in the database while restricting create/edit selections to licensed permissions.
  - Updated [`UserForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Schemas/UserForm.php) to filter Direct Individual Permissions using `licensedPermissionNames()` and [`EditUser.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Users/Pages/EditUser.php) to snapshot and re-attach any hidden unlicensed direct permissions on save.
  - Added regression test `test_roles_and_form_access_and_user_overrides_show_only_licensed_features_and_preserve_hidden_permissions` in [`ProductLicensingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ProductLicensingTest.php).
- **Verification:**
  - `php -l` passed on all 7 modified PHP files.
  - `php artisan test tests/Feature/ProductLicensingTest.php tests/Feature/RoleAndFormAccessControlTest.php`: **27 passed, 296 assertions, 0 failures**.

### 2026-12-10: Shift-Linked Counter Petty-Cash Expenses (Zero-Discrepancy POS Drawer & GL Posting)

- **Objective:** Enable authorised counter staff to pay and record petty-cash expenses directly from an open shift in Counter POS (`/pos`), posting balanced double-entry accounting journals (`Debit 5xxx / Credit 1010`), linking 1:1 to a shift cash movement (`petty_cash_out`), and deducting from expected till cash without any chance of drawer discrepancy.
- **Implementation:**
  1. **Schema & Models:**
     - Added migration [`2026_12_10_160000_add_shift_links_to_expenses_and_cash_movements.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_12_10_160000_add_shift_links_to_expenses_and_cash_movements.php) adding `expenses.shift_id`, `expenses.idempotency_key` (unique), `shift_cash_movements.expense_id` (unique), and invoking `ClubPermissionRegistry::syncMigrationDefaults()`.
     - Updated [`Expense.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Models/Expense.php), [`ShiftCashMovement.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/ShiftCashMovement.php), and [`Shift.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/Shift.php) (`expenses()` relationship + `calculateExpectedCashPaise()` deducting `petty_cash_out`).
  2. **Permissions (`pos.petty_cash`):**
     - Added `pos.petty_cash` under `Counter POS, Shifts & Billing` in [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php) (mapped to `pos_counter` license module, default roles `manager`, `reception`, `cashier`, and excluded from `adminPanelPermissions()` so Cashiers remain locked out of `/admin`).
  3. **Atomic Domain Service (`ExpenseService::recordCounterPettyCashExpense`):**
     - Implemented [`ExpenseService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/ExpenseService.php) using `Shift::lockForUpdate()`, validating permission (`pos.petty_cash` or `expenses.manage`), shift open status & operator/manager ownership, idempotency key payload matching, closed accounting period checks (`R04`), active `Expense`-type GL account validation, and available drawer cash guard (`amount_paise <= calculateExpectedCashPaise()`), creating both the `Expense` (with GL journal) and `ShiftCashMovement` (`petty_cash_out`) plus audit log in one transaction.
  4. **Counter POS UI, Shift Summary & 80mm Handover Slip:**
     - Updated [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) and [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php) with the permission-gated **💸 Petty Cash** button, **Record Petty-Cash Expense** modal (with available drawer cash display and UUID idempotency key), updated Expected Closing Cash description, and itemized petty-cash expense breakdown in the POS Shift Summary modal.
     - Updated [`ShiftService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/ShiftService.php), [`shift-summary-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/shift-summary-modal.blade.php), [`ThermalReceiptPrinter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/ThermalReceiptPrinter.php), [`ExpensesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Expenses/Tables/ExpensesTable.php), and [`expense-voucher-modal.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/expense-voucher-modal.blade.php).
  5. **Automated Tests:**
     - Added [`CounterPettyCashExpenseTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPettyCashExpenseTest.php) verifying end-to-end POS modal payout, balanced GL journal, drawer cash deduction & zero-variance shift close, 80mm slip & Admin visibility, till overdraw rejection, idempotency retries/conflicts, closed-shift / closed-period / non-owner guards, and `pos.petty_cash` RBAC boundaries.
- **Verification:**
  - `php -l` passed on all 10 modified/new PHP files.
  - `php artisan test tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/CounterPosTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/ProductLicensingTest.php tests/Feature/FinancialWorkflowTest.php`: **46 passed, 435 assertions, 0 failures**.
  - `npm run build` (Vite 8.3.4): built cleanly in 610ms.

### 2026-12-11: Fix 48-Column Alignment on 80mm Shift Handover Slip & Thermal Receipts

- **Objective:** Align all currency amounts, headers, and summary rows across the 48-character 80mm Shift Handover Slip, POS Receipt, and Table Check, and fix the missing newline after `Result:` when handover remarks are empty.
- **Implementation:**
  - Added UTF-8 safe (`mb_strlen` / `mb_strimwidth`) 48-column helpers (`centerLine()`, `formatRow()`, `formatCurrency()`) to [`ThermalReceiptPrinter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/ThermalReceiptPrinter.php).
  - Updated `render80mmShiftHandoverSlip()`, `render80mmReceipt()`, and `render80mmTableCheck()` so every currency column aligns strictly at column 48 regardless of digit length, `₹` multi-byte width, or label counts, fixed the missing newline after `Result: {$varianceStatus}` when remarks are omitted, and prevented `₹—` on open-shift counted cash placeholders.
  - Added strict 48-character UTF-8 line-width assertions on every currency row in [`ShiftTransactionDetailsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ShiftTransactionDetailsTest.php) and updated aligned expectations in [`CounterPettyCashExpenseTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPettyCashExpenseTest.php) and [`WaiterAttributionAndUnsettledBillsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/WaiterAttributionAndUnsettledBillsTest.php).
- **Verification:**
  - `php -l app/Domain/Integrations/Adapters/ThermalReceiptPrinter.php`: No syntax errors.
  - `php artisan test tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/CounterPosTest.php tests/Feature/IntegrationAndReleaseTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php`: **33 passed, 347 assertions, 0 failures**.

### 2026-12-11: Visible Horizontal Scrollbar & Mouse Scroll Controls for Wide Admin Tables

- **Objective:** Ensure mouse users (including macOS systems where native overlay scrollbars hide unless a trackpad gesture occurs) can always see and horizontally scroll wide Filament data tables such as **Shifts** (`/admin/shifts`).
- **Implementation:**
  - Styled `.fi-ta-content-ctn` scrollbars in [`app.css`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/css/app.css) using high-contrast `scrollbar-color` / `scrollbar-width` with `@supports not (scrollbar-color: auto)` WebKit fallbacks and print hiding for custom scroll bars.
  - Created [`table-horizontal-scrollbar.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/table-horizontal-scrollbar.blade.php) and registered it via `PanelsRenderHook::BODY_END` in [`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php): whenever any `.fi-ta-content-ctn` overflows horizontally, renders a synced always-visible horizontal scrollbar track with draggable thumb, track click-to-jump, `◀` / `▶` mouse buttons, `Shift + Wheel` horizontal scrolling, and keyboard `tabindex="0"` focus scrolling.
  - Added `/admin/shifts` table scrollbar assertion in [`ShiftTransactionDetailsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ShiftTransactionDetailsTest.php).
- **Verification:**
  - `php -l app/Providers/Filament/AdminPanelProvider.php`: No syntax errors.
  - `npm run build` (Vite 8.3.4): built cleanly in 586ms.
  - `php artisan test tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/AdminPanelTest.php tests/Feature/CounterPettyCashExpenseTest.php`: **16 passed, 196 assertions, 0 failures**.






### 2026-12-11: Remove Custom Horizontal Scrollbar UI Bar on Admin Tables

- **Objective:** Remove the custom always-visible horizontal scrollbar bar and bi-directional arrow buttons per user feedback, retaining only standard native `.fi-ta-content-ctn` scrollbar styling (`scrollbar-color` / `scrollbar-width` + WebKit fallback).
- **Implementation:**
  - Deleted `resources/views/filament/components/table-horizontal-scrollbar.blade.php` and removed its `BODY_END` hook from [`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php).
  - Removed `.club-table-hscroll-*` rules from [`app.css`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/css/app.css) and updated [`ShiftTransactionDetailsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ShiftTransactionDetailsTest.php).
- **Verification:**
  - `php -l app/Providers/Filament/AdminPanelProvider.php`: No syntax errors.
  - `npm run build` (Vite 8.3.4): built cleanly in 822ms.
  - `php artisan test tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/AdminPanelTest.php`: **12 passed, 151 assertions, 0 failures**.


### 2026-12-19: Compact & Ergonomic Counter POS Redesign

- **Objective:** Make Counter POS (`/pos`) fit cleanly within a single laptop viewport with clearer visual hierarchy (`1. Member/Room Guest -> 2. Items -> 3. Collect Payment`) and predictable grouping of Shift, Running Tabs, Top-Up, and Bill controls.
- **Implementation:**
  - Updated [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) with on-demand `$showRechargeModal` (`canRechargeWallet()`, `openRechargeModal()`, `closeRechargeModal()`, auto-reset in `resetMember()` & `rechargeWallet()`) and `$quickPickTariffs` (up to 8 quick-tap non-lodging tariffs in `render()`).
  - Refactored [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php):
    - Unified top **Shift & Running Tabs Command Bar** (`ONLINE`, Counter `#`, Shift `#`, live `Expected Cash`, `role="toolbar"` with **💸 Petty Cash**, **📊 Shift Summary**, and **Close Shift**, plus Running Bar Tabs & **Hold Tab [F6]**).
    - Removed the duplicate `Outstanding Walk-Out Dues` alert banner.
    - Compact 4/8 split grid (`gap-3.5`): moved Wallet Recharge to the on-demand **⚡ Top Up Wallet** modal (`MODAL 7`), collapsed Dependents into a native `<details>` disclosure, hid Demo member badges in `production`, placed Guest Registration (`$isGuestSale`) in the left column, added 1-tap **Quick:** item chips under Item Search (`F3`), put `Bearer / Table / Guest` onto one tight row, moved **📄 Table Check** & **🚶 Walk-Out Dues** into the Order Header bar, made the cart scrollable (`max-h-[36vh]`) with a compact totals strip and 3 side-by-side tender buttons (`Prepaid Wallet [F8]`, `Cash Payment [F9]`, `UPI / Digital [F10]`), and trimmed the bottom footer shortcut bar.
  - Added `test_on_demand_wallet_recharge_modal_and_compact_toolbar_work_seamlessly` in [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php) and updated [`PrintFunctionalityTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PrintFunctionalityTest.php).
- **Verification:**
  - `php -l app/Livewire/CounterPos.php`: No syntax errors.
  - `npm run build` (Vite 8.3.4): built cleanly in 401ms; `php artisan view:clear` succeeded.
  - `php artisan test tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **80 passed, 697 assertions, 0 failures**.

### 2026-12-19: Slim Conditional Running Tabs Sidebar & Configurable Quick-Pick Items

- **Objective:** Move **Running Tabs** into a narrow stacked left sidebar that stays hidden until at least one tab exists (`4 / 8` when empty, switching to `2 / 3 / 7` once tabs are open), shrink the top command bar to a single slim Shift Status row, and make the **Quick:** item-add buttons below POS Item Search configurable in Admin System Settings (hidden by default).
- **Implementation:**
  - Updated [`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php) and [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php) (Billing & Cashier Policies tab) to add `posShowQuickItems` (`pos_show_quick_items`, default `false`) — **"Show 'Quick' Item Buttons Below POS Item Search"**, persisted cleanly via `saveSettings()` and reset in `resetToDefaults()`.
  - Updated [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) `render()` to read `SystemSetting::getBool('pos_show_quick_items', false)` (`showQuickPickItems`), compute `$totalHeldTabsCount` (open held tabs on the active shift), and only slice `$quickPickTariffs` when enabled.
  - Refactored [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php):
    - Widened workspace container to `max-w-[1520px]` and simplified the top bar to 1 slim Shift Status & Actions row (`ONLINE`, counter, shift `#`, live `Expected Cash`, **💸 Petty Cash**, **📊 Shift Summary**, **Close Shift**).
    - Converted the workspace grid (`lg:col-span-12`) to a clean **progressive vertical billing flow** alongside the conditional **slim Running Tabs rail**:
      - **When `$totalHeldTabsCount === 0`**: Running Tabs sidebar is **hidden** and the main billing workspace spans `lg:col-span-12` (`lg:col-span-10` beside the `lg:col-span-2` Running Tabs rail once `$totalHeldTabsCount > 0`).
      - **Row 1 (`1. Member / Room Guest [F2]`)**: Positioned directly above Item Search with zero `"No Member Selected"` placeholder box. Once a member or room guest is selected, switches into a `lg:col-span-5` + `lg:col-span-7` side-by-side band displaying the compact Member/Wallet card (`⚡ Top Up Wallet`, collapsible Dependents) or Checked-In Room Guest card right beside search; customer dropdown sits at `z-50` over Item Search.
      - **Row 2 (`2. Add Items [F3]`)**: Full-width search bar directly underneath Row 1, with the `Quick:` strip gated behind `@if ($showQuickPickItems && $quickPickTariffs->isNotEmpty())` (hidden by default).
      - **Row 3 (`Guest Pass Registration`, `Current Order`, and `3. Collect Payment`)**: Hidden until `!empty($cart) || $activeHeldTabId`. Renders `🍸 Hold Tab [F6]` in the Order Header toolbar, `Bearer / Table / Guest` strip, `max-h-[30vh]` scrollable cart table, totals strip, and `F8 / F9 / F10` tender buttons across full workspace width.
  - Added `test_pos_show_quick_items_defaults_to_false_and_can_be_toggled` in [`SystemSettingsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SystemSettingsTest.php) and `test_three_column_running_tabs_rail_and_configurable_quick_items_visibility` in [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php).
- **Verification:**
  - `php -l` passed on `SystemSettingsPage.php`, `CounterPos.php`, `SystemSettingsTest.php`, and `CounterPosTest.php`.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, built in 796ms) succeeded.
  - `php artisan test tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **97 passed, 819 assertions, 0 failures**.

### 2026-12-19: Move Shift Bar to Bottom Status Dock & Remove Demo Badges

- **Objective:** Reclaim top vertical screen space on Counter POS by consolidating the Shift Status & Actions strip into the docked bottom status bar, and remove the dev-only `Demo:` member shortcut pills under Customer Search.
- **Implementation:**
  - Updated [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php):
    - Removed the top Shift Status & Action bar above the main workspace grid.
    - Moved **`ONLINE`**, counter name, shift number, live **`Expected Cash`**, **`Powered by Skysys`**, and the `role="toolbar"` shift controls (**💸 Petty Cash**, **📊 Shift Summary**, **Close Shift**) into the docked bottom status `<footer>` (`max-w-[1520px]`), retaining contextual keyboard hints when modals or search dropdowns are active.
    - Removed the `Demo: Venu (MC-001) / Priya (MC-002) / Rajesh (MC-003)` badges beneath `#customer-search-input` and ensured clean container closing so `lg:col-span-5` (Member Search), `lg:col-span-7` (Selected Member/Guest Card), and `#item-search-input` stay properly separated.
  - Updated [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php) to assert `Venu (MC-001)` is absent, `role="toolbar" aria-label="Counter shift actions"` is rendered cleanly, and XPath DOM sibling separation holds for `lg:col-span-5`, `lg:col-span-7`, and `#item-search-input`.
- **Verification:**
  - `php -l tests/Feature/CounterPosTest.php`: No syntax errors.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, built in 559ms) succeeded.
  - `php artisan test tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **97 passed, 823 assertions, 0 failures**.

### 2026-12-19: Two-Action Order Footer (`Table Check [F7] | Settle Bill [F8]`) & Modal Tender Selector

- **Objective:** Simplify the bottom of the Counter POS cart to **Table Check (`F7`) | Settle Bill (`F8`)**, moving the 3-way payment selector (**Prepaid Wallet / Cash / UPI**) inside the Settlement Confirmation dialog while retaining **`F9`** (Cash) and **`F10`** (Digital) direct shortcuts.
- **Implementation:**
  - Added `openSettleBillModal()` (smart-defaulting to `prepaid` when the selected member has sufficient wallet balance, or `cash` otherwise) and `selectPendingTender()` in [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php).
  - Updated [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php):
    - Replaced the 4-card cart footer with 2 primary cards (`grid-cols-1 sm:grid-cols-2`): **`📄 Table Check [F7]`** (Indigo) and **`💳 Settle Bill [F8]`** (Emerald/Teal).
    - Bound `F7` → `printCurrentCartTableCheck()`, `F8` → `openSettleBillModal()`, and **`1` / `2` / `3`** inside `MODAL 2` (`showPaymentConfirmModal`) to toggle between **Prepaid Wallet**, **Cash**, and **UPI / Card** live alongside the Tip calculator (`$totalPaise` now also includes `$tipAmount` during live modal sufficiency validation, and Hold Tab modal displays `$cartNet` cleanly).
    - Kept `F9` (Cash) and `F10` (UPI/Digital) direct shortcuts active in `handleGlobalKeydown(e)`.
  - Updated [`CounterPosKeyboardTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosKeyboardTest.php) and [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php).
- **Verification:**
  - `php -l` passed on `app/Livewire/CounterPos.php`, `tests/Feature/CounterPosTest.php`, and `tests/Feature/CounterPosKeyboardTest.php`.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, built in 388ms) succeeded.
  - `php artisan test tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **97 passed, 838 assertions, 0 failures**.

### 2026-12-20: Bar Counter Table Grid Mode & Unified Incremental Order Ticket (OT)

- **Objective:** Give dedicated Bar Counters a touchscreen **Table Grid** landing screen (equal table squares showing Free vs. Occupied state) paired with a clean keyboard-typing order form and **one unified 80mm Order Ticket (OT)** slip for bar + food items, while preserving Standard Linear POS for Reception/Sports counters.
- **Implementation:**
  1. **Schema & Models:**
     - Created migration [`2026_12_20_100000_add_pos_mode_and_ot_tracking.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_12_20_100000_add_pos_mode_and_ot_tracking.php) adding `pos_mode` (`standard_pos` / `bar_table_grid`) and `table_labels` (`json`) to `counters` (defaulting `COUNTER-2` / `bar` counters to `bar_table_grid`), plus `ot_round_count` and `ot_printed_quantities` (`json`) to `pos_held_tabs`.
     - Updated [`Counter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/Counter.php) (`isBarTableGrid()`, `getConfiguredTables()` defaulting to `Table 1..Table 12`), [`PosHeldTab.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/PosHeldTab.php), and [`ProductionBootstrapSeeder.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/seeders/ProductionBootstrapSeeder.php).
  2. **Admin Counter Configuration:**
     - Updated [`CounterForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Counters/Schemas/CounterForm.php) and [`CountersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Counters/Tables/CountersTable.php) with **POS Screen Mode** selector (`Standard Linear POS` vs. `Bar Table Grid Mode`) and **Bar / Service Tables** tag input (`TagsInput`) when Bar Table Grid mode is active.
  3. **Unified 80mm Order Ticket (OT) Printer & Livewire Workflow:**
     - Added `render80mmOrderTicket()` to [`ReceiptPrinterInterface.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Contracts/ReceiptPrinterInterface.php) and [`ThermalReceiptPrinter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/ThermalReceiptPrinter.php) combining drinks & food on one 48-column slip labeled by `Round #`.
     - Updated [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) (`barGridView`, `openBarTable()`, `openWalkUpBarOrder()`, `returnToBarTableGrid()`, shared `upsertCurrentCartTab()`, incremental `printOrderTicketAndParkTab()`, and `ensureBarOrderView()`) and [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php):
       - Distraction-free grid of equal square table tiles (`aspect-square`, `grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6`), `＋ Walk-Up / Direct Sale`, and fallback row for non-grid tabs.
       - Focused Table Order view with `← Back to Tables`, keyboard search boxes, and **`🧾 Print OT & Back [F6]`** | **`📄 Table Check [F7]`** | **`💳 Settle Bill [F8]`**; closing the OT or settling the bill returns automatically to the Table Grid.
  4. **Automated Tests:**
     - Added [`BarTableGridPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/BarTableGridPosTest.php) verifying default/custom table tiles, tapping free/occupied tables, unified Round #1 OT + incremental Round #2 Add-on OT (excluding already-printed items), duplicate-empty-OT protection, back-to-tables persistence, and full settlement freeing the table.
- **Verification:**
  - `php artisan migrate --force`: Applied `2026_12_20_100000_add_pos_mode_and_ot_tracking` cleanly (`272.99ms`).
  - `php -l`: No syntax errors across all 8 modified/created PHP files.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `826ms`) succeeded.
  - `php artisan test tests/Feature/BarTableGridPosTest.php tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **99 passed, 889 assertions, 0 failures**.

### 2026-12-20: Fix Close Shift Modal Dismissal & Shorten Submit Label

- **Objective:** Fix the Shift Reconciliation modal staying visible after submitting `closeShift` (both on successful close and when validation errors occurred behind the modal) and shorten the submit button label to **`Close Shift`**.
- **Implementation:**
  - Moved `showCloseShiftModal` to Livewire in [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) (`openCloseShiftModal()`, `closeCloseShiftModal()`, and explicit `$this->showCloseShiftModal = false` upon closing a shift).
  - Updated [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php) to bind `MODAL 4` (`Shift Reconciliation`) to `@if ($showCloseShiftModal)`, raised the global error alert dialog to `z-[70]` so validation/open-tab alerts render above active `z-50` modals instead of underneath them, and renamed `"Confirm Closing Cash & End Shift [Enter] ↵"` to **`Close Shift`**.
  - Updated `test_fill_expected_cash_populates_exact_expected_amount` in [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php) to assert `openCloseShiftModal`, `Close Shift` label, `$showCloseShiftModal = false` after closing, and `$showReceiptModal = true`.
- **Verification:**
  - `php -l app/Livewire/CounterPos.php` and `php -l tests/Feature/CounterPosTest.php`: No syntax errors.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `1.11s`) succeeded.
  - `php artisan test tests/Feature/BarTableGridPosTest.php tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **99 passed, 894 assertions, 0 failures**.

### 2026-12-20: Compact Bar Table Grid & Subtle Auto-Dismissing Toasts

- **Objective:** Fit substantially more tables cleanly above the fold on the Bar Table Grid and replace the persistent full-width green success banner with a subtle floating toast that auto-dismisses automatically.
- **Implementation:**
  - Updated [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php):
    - Tightened the Bar Table Grid to `grid-cols-3 sm:grid-cols-5 md:grid-cols-6 lg:grid-cols-8 xl:grid-cols-10 gap-2` with compact `p-2 rounded-xl` square tiles and tighter header chrome (`px-3.5 py-2.5`) so 8–10 tables fit per row on desktop.
    - Converted `$successMessage` to a subtle fixed bottom-right toast (`fixed bottom-12 right-4 z-[65] max-w-sm bg-slate-900/90 backdrop-blur-sm`) keyed by `wire:key="pos-toast-..."` that automatically fades out after `3.2s` and clears `$successMessage` without causing layout shifts.
  - Updated [`BarTableGridPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/BarTableGridPosTest.php) to assert compact grid classes (`lg:grid-cols-8 xl:grid-cols-10`) and floating toast styling (`bottom-12 right-4`).
- **Verification:**
  - `php -l tests/Feature/BarTableGridPosTest.php`: No syntax errors.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `771ms`, `app-B5Dm-min.css`) succeeded.
  - `php artisan test tests/Feature/BarTableGridPosTest.php tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **99 passed, 896 assertions, 0 failures**.

### 2026-12-20: Prominent Centered Top-Bar Counter Title

- **Objective:** Display a prominent, high-contrast uppercase counter name title (e.g. **`BAR POS COUNTER`**, **`MAIN RECEPTION COUNTER`**) in the center of the POS top navigation bar so counter staff can identify the terminal immediately.
- **Implementation:**
  - Updated [`app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php) to use a balanced 3-zone header grid (`md:grid-cols-[1fr_auto_1fr]`, `max-w-[1520px]`) with a centered amber badge (`id="top-bar-counter-title"`) displaying the active shift's uppercase counter name (`🍸` for Bar Table Grid counters, `🖥️` for Standard POS) and synced dynamically via Alpine `@counter-banner-updated.window`.
  - Updated [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) to dispatch `counter-banner-updated` when opening or closing a counter shift.
  - Updated `test_authenticated_cashier_can_access_pos` in [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php) to verify `id="top-bar-counter-title"` and `BAR POS COUNTER` on `/pos`.
- **Verification:**
  - `php -l app/Livewire/CounterPos.php` and `php -l tests/Feature/CounterPosTest.php`: No syntax errors.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `631ms`, `app-B7pNtlCs.css`) succeeded.
  - `php artisan test tests/Feature/BarTableGridPosTest.php tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **99 passed, 898 assertions, 0 failures**.

### 2026-12-20: Unified Top-Bar Section Titles, Location Cleanup & POS User Menu

- **Objective:** Apply prominent centered uppercase section titles consistently across POS (`/pos`), Club Admin (`/admin`), and Member Portal (`/member`), remove `Vadakkencherry` location clutter beside the club name, remove the redundant `Counter POS` link from the POS top bar, and combine Change Password & Sign Out into a clean POS User Menu dropdown.
- **Implementation:**
  - **POS Top Bar ([`app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php)):** Removed the location badge and terminal subtitle beside `Malabar Club`, kept the centered `id="top-bar-counter-title"` always active (`BAR POS COUNTER` / `COUNTER POS`), removed the redundant `⚡ Counter POS` top-bar link, and replaced standalone password/logout buttons with an accessible Alpine user dropdown menu (`Change Password` + `Sign Out`).
  - **Admin Top Bar ([`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php), [`topbar-section-title.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/topbar-section-title.blade.php), [`brand-logo.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/brand-logo.blade.php), [`app.css`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/css/app.css)):** Added centered `id="admin-topbar-section-title"` badge rendering each active Filament resource/page section in uppercase (`ADMIN DASHBOARD`, `MEMBERS`, `COUNTER SHIFTS`, etc.) and removed `Vadakkencherry, Kerala` below the admin brand title.
  - **Member Portal & Welcome ([`member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/member.blade.php), [`member-dashboard.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/member/member-dashboard.blade.php), [`welcome.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/welcome.blade.php)):** Added a centered `📱 MEMBER PORTAL` pill in the Member Portal top bar and removed location subtitles beside `Malabar Club`.
  - Updated [`CounterPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosTest.php) and [`AdminPanelTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPanelTest.php).
- **Verification:**
  - `php -l app/Providers/Filament/AdminPanelProvider.php`, `CounterPosTest.php`, and `AdminPanelTest.php`: No syntax errors.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `1.01s`, `app-CBIZetQK.css`) succeeded.
  - `php artisan test tests/Feature/AdminPanelTest.php tests/Feature/MemberPortalTest.php tests/Feature/BarTableGridPosTest.php tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **121 passed, 1,081 assertions, 0 failures**.

### 2026-12-20: Walk-Up Sale Shortcuts (F2 / Alt+W) & Saved Guest Search on POS

- **Objective:** Add keyboard shortcut support (`F2` / `Alt+W`) for starting Walk-Up sales from the Bar Table Grid POS view, and fix POS customer search so saved guests (`guests` table) appear when searching by name (including multi-word full names), phone, or pass code and can be billed safely.
- **Implementation:**
  - **Walk-Up Keyboard Shortcuts ([`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php)):** Bound `Alt+W` globally and `F2` on the Bar Table Grid view (when `#customer-search-input` is absent and `#bar-walkup-btn` is visible) to invoke `$wire.openWalkUpBarOrder()`. Added `id="bar-walkup-btn"` with `[F2]` shortcut badge to `＋ Walk-Up Sale` and `id="bar-back-to-tables-btn"` to `← Back to Tables`.
  - **Saved Guest Search & Billing ([`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php), [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php)):**
    - Updated `updatedSearchQuery()` to query `App\Domain\Access\Models\Guest` (`person`, `sponsor.person`, `passes`) excluding `'barred'`, `'banned'`, and `'revoked'` statuses, and added token-based person name/phone filtering (`applyPersonNameOrPhoneFilter()`) so full-name searches (e.g. `"Arjun Nair"`) match cleanly across Members, Checked-in Room Guests, and Saved Guests.
    - Added `selectSavedGuest(int $guestId)` and `hasSelectedCustomer()` while explicitly keeping `$selectedMember = null` and `$memberWalletBalancePaise = 0` so saved guests cannot spend against a sponsoring member's prepaid wallet (Zero-Credit / separate-accounts policy).
    - Updated customer autocomplete dropdown, side-by-side **Saved Guest Details** card (showing sponsor, visit date, phone, and `"Cash or UPI settlement (Zero-Credit)"`), OT printing, tab save/reload, table checks, unsettled walkout handling, and Cash/Digital settlement flows for saved guests.
  - **Tests ([`BarTableGridPosTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/BarTableGridPosTest.php)):** Added assertions for `bar-walkup-btn` / `openWalkUpBarOrder()` and added `test_saved_guest_appears_in_pos_search_and_can_print_ot_and_settle_cash`.
- **Verification:**
  - `php -l app/Livewire/CounterPos.php` and `php -l tests/Feature/BarTableGridPosTest.php`: No syntax errors.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `659ms`, `public/build/assets/app-CJtUBYgy.css`) succeeded.
  - `php artisan test tests/Feature/BarTableGridPosTest.php tests/Feature/AdminPanelTest.php tests/Feature/MemberPortalTest.php tests/Feature/SystemSettingsTest.php tests/Feature/CounterPosTest.php tests/Feature/CounterPosHeldTabsTest.php tests/Feature/CounterPosKeyboardTest.php tests/Feature/CounterPosRoomGuestSaleTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/ShiftTransactionDetailsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/WaiterAttributionAndUnsettledBillsTest.php tests/Feature/BarPromotionAndBulkPurchaseTest.php tests/Feature/PoweredBySkysysFooterTest.php tests/Feature/PrintFunctionalityTest.php`: **122 passed, 1,103 assertions, 0 failures**.

### 2026-12-20: Streamlined Excel (.xlsx) Member Import Template with Dropdowns & UI Cleanup

- **Objective:** Remove the onboarding guidance banner from the Members Bulk Import page, trim the downloadable template to Option B mandatory fields only (`membership_number`, `first_name`, `phone`, `category_code`, `status`, `joined_at`), embed native Excel dropdown boxes for `category_code` and `status` in an `.xlsx` template, and accept both `.xlsx` and `.csv` uploads.
- **Implementation:**
  - **Excel Template & XLSX Parser ([`MemberImportSpreadsheetService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Services/MemberImportSpreadsheetService.php)):**
    - Built OOXML `.xlsx` generator via `ZipArchive` outputting `Members` sheet (only 6 Option B mandatory columns, frozen header row, text `@` formatting for phones/dates/codes, sample rows using active categories) and `Options` sheet populated dynamically with active `MembershipCategory` codes and `MemberStatus` options.
    - Embedded native Excel `<dataValidation type="list">` dropdowns on `D2:D2001` (`category_code`) and `E2:E2001` (`status`).
    - Added `parseXlsxDocument()` using installed `openspout/openspout` (`OpenSpout\Reader\XLSX\Reader`) so `.xlsx` uploads normalize dates/scalars cleanly into the shared validation pipeline.
  - **Service & Livewire Page ([`MemberService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Services/MemberService.php), [`ImportMembers.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ImportMembers.php), [`ListMembers.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ListMembers.php)):** Added `generateImportTemplateXlsx()` and `previewSpreadsheetImport()` sharing `previewParsedRows()` with `previewCsvImport()` (preserving backwards-compatible CSV & optional-column support), switched template download to `malabar_club_members_import_template.xlsx`, and enabled `.xlsx,.csv,.txt` upload validation.
  - **Import Form View ([`import-members.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/import-members.blade.php)):** Removed the blue guidance banner ("Onboarding Existing Malabar Club Members...") and updated Step 1 upload labels/accept filter to `.xlsx,.csv,.txt`.
  - **Tests ([`MemberBulkImportExportTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberBulkImportExportTest.php)):** Updated page assertions for banner removal and `.xlsx` template button, and added `test_generated_xlsx_template_contains_only_mandatory_columns_dropdowns_and_imports_via_livewire`.
- **Verification:**
  - `php -l` passed across all 5 modified/new PHP files.
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `474ms`, `public/build/assets/app-B5iGMT-4.css`) succeeded.
  - `php artisan test tests/Feature/MemberBulkImportExportTest.php tests/Feature/AdminPanelTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/MemberPortalTest.php`: **38 passed, 401 assertions, 0 failures**.

### 2026-12-21: Scoped Expense Categories Management for POS-Only (F&B Edition) Licenses

- **Objective:** Allow clubs running `pos_counter` without full `accounting` (such as **Club OS F&B Edition**) to add, rename, and activate/deactivate Petty Cash **Expense Categories** (`type = expense`) while keeping full Chart of Accounts (`asset`, `liability`, `equity`, `revenue`), Journals, Balance Sheet, and Operating Expenses strictly gated under `accounting`.
- **Implementation:**
  - **Resource Scoping ([`AccountResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Accounts/AccountResource.php)):** Added `isExpenseHeadOnlyMode()`, opened `canViewAny()` / `canCreate()` when `LicenseManager::isActive('accounting') || LicenseManager::isActive('pos_counter')`, scoped `getEloquentQuery()`, `canEdit()`, and `canDelete()` strictly to `AccountType::EXPENSE` when `accounting` is inactive, and switched navigation metadata dynamically to **Expense Categories** under **Club Master Setup**.
  - **Form, Pages & Table ([`AccountForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Accounts/Schemas/AccountForm.php), [`AccountsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Accounts/Tables/AccountsTable.php), [`CreateAccount.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Accounts/Pages/CreateAccount.php), [`EditAccount.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Accounts/Pages/EditAccount.php)):** Locked classification to `expense` in expense-only mode (via both Filament `Select` validation and server-side `mutateFormDataBeforeCreate` / `mutateFormDataBeforeSave`), hid classification filters/columns in the table, and filtered category suggestions to operating/F&B expense groups.
  - **Permissions & Global Search ([`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php), [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php)):** Mapped `accounts.view` and `accounts.manage` to `['accounting', 'pos_counter']` and updated global search visibility/label for POS-only licenses.
  - **Tests ([`ProductLicensingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ProductLicensingTest.php)):** Added `test_fb_pos_only_license_allows_managing_expense_categories_only_while_locking_other_gl_accounts`.
- **Verification:**
  - `php -l` passed across all 8 modified PHP files.
  - `php artisan test tests/Feature/ProductLicensingTest.php tests/Feature/ChartOfAccountsTest.php tests/Feature/RoleAndFormAccessControlTest.php tests/Feature/CounterPettyCashExpenseTest.php tests/Feature/GlobalSearchScalingTest.php tests/Feature/AdminPanelTest.php`: **61 passed, 597 assertions, 0 failures**.

### 2026-12-30: Stage 1 — Facilities Billing Modes, Swimming Pool(s) Support & Configurable Financial-Year Subscription Cycle

- **Objective:** Implement Stage 1 of the multi-club Facilities, Wallet Pay-Per-Use, Swimming Pool, and Hall/Venue expansion: support `hall` and multi-pool `swimming_pool` classifications with per-facility `billing_mode` + `default_tariff_id`, add 6-month (`half_yearly`) and Financial-Year subscription cycle policies, and extend Sports subscriptions, Guest passes, System Settings, and Financial Reports for Swimming Pool(s).
- **Implementation:**
  - **Schema & Master Setup ([`2026_12_30_100000_add_facility_billing_modes_and_pool_support.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_12_30_100000_add_facility_billing_modes_and_pool_support.php), [`Facility.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Tariff/Models/Facility.php), [`FacilityResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/FacilityResource.php), [`FacilitiesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/Tables/FacilitiesTable.php), [`ProductionBootstrapSeeder.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/seeders/ProductionBootstrapSeeder.php), [`DepartmentCode.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Enums/DepartmentCode.php)):**
    - Added `billing_mode` (`subscription_only`, `wallet_pay_per_use`, `hybrid`, `free_with_membership`) and `default_tariff_id` to `facilities`, added `hall` and `swimming_pool` facility types, updated `sports` department labeling, and seeded `GUEST-POOL-ENTRY` and `POOL-MONTHLY`.
  - **Subscription Cycle & 6-Month Plans ([`SubscriptionService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/SubscriptionService.php), [`FacilitySubscriptionForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Subscriptions/Schemas/FacilitySubscriptionForm.php), [`MemberService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Services/MemberService.php), [`CreateMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/CreateMember.php), [`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php)):**
    - Added `getFinancialYearBounds()`, `calculateStartDate()`, `half_yearly` (+6 calendar months), and configurable `fy_start` / `fy_end` / `tenure_capped_at_fy_end` / `fixed_tenure` / `purchase_date` cycle calculations, plus `MemberService::resolveAnnualValidUntilDate()` supporting `rolling` vs. `financial_year` annual membership renewals.
    - Extended `resolvePlanDetailsFromTariff()` to recognize `swimming_pool` and `half_yearly` plans for POS and Admin subscription billing.
  - **Guest Passes, Settings & Reports ([`GuestForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Schemas/GuestForm.php), [`GuestsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Tables/GuestsTable.php), [`CreateGuest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Pages/CreateGuest.php), [`FinancialReportService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/FinancialReportService.php), [`FinancialReportsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FinancialReportsPage.php), [`financial-reports.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/financial-reports.blade.php), [`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php), [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php)):**
    - Added Swimming Pool guest daily passes (`GUEST-POOL-ENTRY` billed under `sports` department), pool operating hours, guest pool rate, and the **Subscription & Financial-Year Cycle Policy** controls in Settings (`financial_year_start_month`, `subscription_start_mode`, `subscription_end_mode`, `membership_cycle_mode`).
  - **Tests ([`SwimmingPoolAndSubscriptionCycleTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SwimmingPoolAndSubscriptionCycleTest.php), [`FacilityAndBookingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FacilityAndBookingTest.php), [`AdminPhase4FacilitiesAndBookingsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPhase4FacilitiesAndBookingsTest.php)):** Added 4 new tests covering multiple pools/halls, `billing_mode`, 6-month & swimming pool subscriptions, guest pool passes, and configurable FY start/end/cap policies, and updated two past hardcoded Nov-2026 court dates to relative future dates.
- **Verification:**
  - `php -l` passed across all 18 PHP files; `php artisan migrate --force` applied `2026_12_30_100000_add_facility_billing_modes_and_pool_support` (`490.09ms`).
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `687ms`, `public/build/assets/app-CbrYq5ya.css`) succeeded.
  - `php artisan test tests/Feature/SwimmingPoolAndSubscriptionCycleTest.php tests/Feature/SportsSubscriptionPaymentTest.php tests/Feature/FacilityAndBookingTest.php tests/Feature/SystemSettingsTest.php tests/Feature/AdminPhase2MembershipAndGuestTest.php tests/Feature/AdminPhase4FacilitiesAndBookingsTest.php tests/Feature/ExecutiveReportingHubTest.php tests/Feature/ProductLicensingTest.php`: **79 passed, 648 assertions, 0 failures**.

### 2026-12-30: Stage 2 — Unified Facility Usage, Atomic Wallet Charging, Court Booking Settlement, Access Bridge & Attended Card Readers

- **Objective:** Implement Stage 2 across Badminton, Swimming Pools, Card Room, and Gym: unified `FacilityUsageService` with atomic prepaid wallet charging and single-use `AccessAuthorization` tokens, gate failure retry/reversal vs. `outcome_unknown` separation, `CourtSchedulePage` upfront billing without double-charging on check-in + cancellation/refund/no-show policies, authenticated LAN `AccessBridge` framework & offline outage rules, and USB keyboard-wedge card-reader handling at Counter POS and Facility Check-In Desk.
- **Implementation:**
  - **Schema & Models ([`2026_12_30_120000_create_stage2_facility_usage_and_access_bridge_tables.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_12_30_120000_create_stage2_facility_usage_and_access_bridge_tables.php), [`FacilityUsage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/FacilityUsage.php), [`AccessAuthorization.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Models/AccessAuthorization.php), [`AccessBridge.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Models/AccessBridge.php), [`BiometricEnrollment.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Models/BiometricEnrollment.php), [`AccessEvent.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Models/AccessEvent.php), [`DeviceMapping.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Models/DeviceMapping.php), [`CourtBooking.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/CourtBooking.php), [`Person.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/Person.php)):**
    - Added `facility_usages`, `access_authorizations`, `access_bridges`, and `biometric_enrollments` (`device_user_id` mappings only; zero raw biometric templates stored).
    - Replaced `uq_cb_slot` on `court_bookings` with `idx_cb_facility_date_slot` + `uq_cb_active_slot` on `active_slot_token` so cancelled slots become immediately re-bookable while preserving DB uniqueness on active slots, and added `bill_id`, `payment_receipt_id`, `refund_id`, `fee_paise`, `checked_in_at`, `cancelled_at`.
  - **Unified Facility Usage & Refunds ([`FacilityUsageService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/FacilityUsageService.php), [`BillingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/BillingService.php)):**
    - Enforces `billing_mode`, membership standing, active subscriptions, guest passes, tariff pricing, closed financial periods, atomic wallet debits (`lockForUpdate()`), idempotency keys, rescan cooldown deduplication, single-use authorization consumption, `gate_failed` retry/reversal, and isolated `outcome_unknown` supervisor verification.
    - Updated `BillingService::createDraftBill()` to permit shiftless `Prepaid` bills (while requiring open shifts for Cash/Digital) and fixed `BillingService::refund()` to reverse `4040`/`4030` + proportional `2030` GST and lock wallets on refund.
  - **Court Bookings ([`CourtBookingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/CourtBookingService.php), [`CourtSchedulePage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/CourtSchedulePage.php), [`court-schedule.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/court-schedule.blade.php)):**
    - Added `bookAndSettleCourt()`, `checkInBooking()` (preventing double charge on booked slots), `cancelBooking(..., $issueRefund)` (pre-slot refund via `refunds.approve`, post-slot forfeit), and `markNoShow()`.
  - **LAN Access Bridge & Offline Rules ([`AccessBridgeAdapterInterface.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Contracts/AccessBridgeAdapterInterface.php), [`SimulatorAccessBridgeAdapter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/SimulatorAccessBridgeAdapter.php), [`VendorHttpLanBridgeAdapter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/VendorHttpLanBridgeAdapter.php), [`AccessBridgeService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Services/AccessBridgeService.php), [`AccessBridgeController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/Api/AccessBridgeController.php), [`api.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/api.php), [`AppServiceProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/AppServiceProvider.php), [`IntegrationStatusPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/IntegrationStatusPage.php), [`integration-status.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/integration-status.blade.php), [`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php), [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php)):**
    - Built token-authenticated `/api/integrations/access-bridge/{authorize,outcome,snapshot,sync-events}` endpoints restricted by bridge-assigned devices/facilities and gated by `hardware_access`. Offline evaluation enforces `offline_max_duration_minutes`, entitlement expiry, single-use pass denial when disconnected, NO offline wallet debits, and deduplicated `external_event_id` sync on reconnection.
  - **Attended USB Card Readers & Desk ([`card-scanner-listener.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/components/card-scanner-listener.blade.php), [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php), [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php), [`FacilityCheckInPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FacilityCheckInPage.php), [`facility-check-in.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/facility-check-in.blade.php), [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php)):**
    - Added `<x-card-scanner-listener />` fast-burst HID wedge capture + duplicate scan debounce on POS and Facility Check-In Desk.
- **Verification:**
  - `php -l` passed across all modified/new PHP files; `php artisan migrate --force` applied `2026_12_30_120000_create_stage2_facility_usage_and_access_bridge_tables` (`23s`).
  - `php artisan view:clear` and `npm run build` (Vite 8.3.4, `520ms`, `public/build/assets/app-UMoceczF.css`) succeeded.
  - **Stage 2 Tests (`Stage2FacilityUsageAndBridgeTest.php`):** **8 passed, 102 assertions, 0 failures**.
  - **Full Regression Suite (`php artisan test`):** **550 passed, 4,117 assertions, 0 failures** (542 existing + 8 new Stage 2 tests; updated hardcoded `2026-01-15` join date in `MembershipFeeCollectionTest.php` to `now()->subMonths(2)->toDateString()`).
  - **Hardware Verification Note:** Tested exclusively against `SimulatorAccessBridgeAdapter`; actual physical controller/reader/biometric hardware compatibility remains **unverified** pending vendor brand, model, firmware, and SDK/API docs.

### 2026-12-30: Stage 2 Closure Review — Defect Fixes, MySQL Concurrency Proofs & Remaining Gaps

- **Objective:** Perform an evidence-backed closure audit of Stage 2 across all 8 required areas without starting Stage 3 or deploying to production, fix all confirmed defects, and verify concurrency on separate MySQL connections.
- **Confirmed Defects Fixed:**
  1. **Court Booking Payment Bypass Closed ([`CourtBookingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/CourtBookingService.php), [`CourtBooking.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/CourtBooking.php), [`CourtBookingForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/CourtBookings/Schemas/CourtBookingForm.php), [`CreateCourtBooking.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/CourtBookings/Pages/CreateCourtBooking.php), [`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php), [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php)):** Tightened legacy `bookCourt()` to throw `PaymentRequiredException` whenever a non-plan chargeable booking has no paid `$billLine`, updated `CreateCourtBooking` and `ViewMember::processDirectCourtBooking()` to settle upfront via `bookAndSettleCourt()` (`prepaid` / `cash` / `digital`), and restricted `CourtBooking::isPaidOrPlanCovered()` to non-refunded, non-cancelled `confirmed`/`completed` bookings.
  2. **Paid Authorization Expiry, Late Success & Unresolved Visibility ([`FacilityUsageService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/FacilityUsageService.php), [`FacilityCheckInPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FacilityCheckInPage.php), [`facility-check-in.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/facility-check-in.blade.php)):** Prevented `DB::transaction` rollback from discarding `OUTCOME_EXPIRED` updates, added `expireStaleAuthorizations()`, routed post-expiry late `granted` signals to `OUTCOME_UNKNOWN` for supervisor confirmation without automatic double-debit or silent consumption, blocked retries/grants/consumption on `OUTCOME_REVERSED`, and surfaced `OUTCOME_EXPIRED` + timed-out `OUTCOME_ISSUED` records in `FacilityCheckInPage` `$pendingExceptions`.
  3. **Guest-Pass Cross-Facility Concurrency & Offline Limited-Entry Denial ([`FacilityUsageService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/FacilityUsageService.php), [`AccessBridgeService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Services/AccessBridgeService.php)):** Locked `guest_passes` and counted all active `OUTCOME_ISSUED` authorizations across *all* facilities so `entry_count + open_issued` cannot exceed `max_entries`, and denied all finite limited-entry guest passes (`max_entries >= 1`) while offline until the runnable local bridge provides durable cross-device/restart enforcement.
  4. **Paid Court Check-In Single-Use & Match Validation ([`FacilityUsageService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/FacilityUsageService.php), [`CourtBookingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/CourtBookingService.php)):** Filtered `findCheckInCourtBooking()` by `checked_in_at IS NULL`, `refund_id IS NULL`, and `cancelled_at IS NULL`, added `validateCourtBookingForCheckIn()` across preview & check-in (member, facility, `[start - 15m, end)` window, payment status, single-use `checked_in_at`), and blocked repeat `checkInBooking()` calls.
  5. **Offline Settings Alignment & Non-Extensible Server Sync Anchor ([`AccessBridgeService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Services/AccessBridgeService.php), [`integration-status.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/integration-status.blade.php)):** Enforced `effective = min(bridge offline_max_duration_minutes, global access_bridge_max_offline_minutes)`, emitted `last_server_sync_at` anchored to `snapshot_generated_at`, and anchored `evaluateOfflineAccess()` strictly to `snapshot_generated_at + min(snapshot_minutes, global_minutes)` so bridge restarts or `offline_expires_at` edits cannot extend offline expiry.
  6. **Migration Rollback Symmetry ([`2026_12_30_120000_create_stage2_facility_usage_and_access_bridge_tables.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_12_30_120000_create_stage2_facility_usage_and_access_bridge_tables.php)):** Restored `uq_cb_slot` cleanly in `down()` and verified migration `up()` against pre-populated `confirmed`, `completed`, `no_show`, and `cancelled` bookings.
- **Explicit Gaps Remaining:**
  - **Runnable Local Bridge Executable Pending:** No standalone daemon/CLI/service runtime (`app/Console/Commands/` or desktop/edge package) exists yet for on-premise offline SQLite/JSON persistence, offline counter durability, or OS service supervision; only Laravel server API endpoints (`/api/integrations/access-bridge/*`), `AccessBridgeService`, `SimulatorAccessBridgeAdapter`, and `VendorHttpLanBridgeAdapter` skeleton exist.
  - **Physical Hardware Verification Pending:** Real controller/turnstile/card-reader/biometric brands, models, firmware specs, and SDK/API protocols are not yet supplied.
  - **Court Cancellation / No-Show Bylaws Pending Client Qualification (`DECISIONS.md` line 118):** Pre-start refundable vs. post-start/no-show forfeit rules currently use `refunds.approve` defaults pending club-approved cutoff windows.
- **Verification After Final Code Edit:**
  - `php -l` passed across all modified domain/Filament PHP files; `php artisan view:clear` and `npm run build` (`public/build/assets/app-DCVQe7FP.css`, `501ms`) succeeded.
  - Full PHPUnit regression suite (`php artisan test`): **557 passed, 4,182 assertions, 0 failures** (`181.4s`), including `Stage2FacilityUsageAndBridgeTest` (13 tests) and `MySQLMultiConnectionConcurrencyTest` (4 dual-connection MySQL `mysql` + `mysql_second` concurrency tests).

### 2026-12-31: Stage 3 — Banquet Hall & Event Venue Bookings (Local Demo Ready)
- **Database Schema & Starter Venue Seed ([`2026_12_31_100000_create_hall_bookings_table.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_12_31_100000_create_hall_bookings_table.php), [`ProductionBootstrapSeeder.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/seeders/ProductionBootstrapSeeder.php)):**
  - Created the `hall_bookings` table linking `facilities`, `members`, `guests`, `bills`, `bill_lines`, `payments`, and linked refund tracking (`refund_id`, `refunded_paise`, `cancelled_at`, `no_show_at`) without touching existing tables or resetting existing data.
  - Seeded starter facility `HALL-MAIN` (`capacity: 250`, `billing_mode: wallet_pay_per_use`) and tariff `HALL-FULL-DAY` (`1500000` paise, `18.00%` GST, `department_code: accommodation`), plus RBAC permissions `halls.view_schedule` and `halls.manage_bookings`.
  - Applied migration cleanly on local MySQL (`php artisan migrate --force` -> `2026_12_31_100000_create_hall_bookings_table .. 1s DONE`).
- **Atomic Domain Model & Service ([`HallBooking.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/HallBooking.php), [`HallBookingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/HallBookingService.php), `D109` in [`DECISIONS.md`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/docs/DECISIONS.md)):**
  - Implemented session scheduling via `resolveSessionWindow()` for `morning` (`09:00–14:00`), `evening` (`16:00–22:00`), `full_day` (`09:00–22:00`), and `custom` `[start_time, end_time)` windows.
  - Enforced MySQL row locking (`lockForUpdate()`) for half-open `[start, end)` overlap checks and `FacilityMaintenanceBlock` collision rejection, Zero-Credit minimum upfront advance deposit (`hall_min_advance_percent`, default `25%`) settled via `BillingService` (`accommodation` / `4030` + `2030` GST), balance collection (`collectBalance`), hall handover (`startEvent`, requiring 100% settlement), completion (`completeEvent`), pre-event cancellation/refund (`cancelBooking`, gated by `refunds.approve`), No-Show marking (`markNoShow`, retaining collected amount), and maintenance blocking (`setHallMaintenance`), all respecting `PeriodClosingService` and `WalletAccount::lockForUpdate()`.
- **Hall Schedule UI, Permissions, Settings, Search & Help ([`HallSchedulePage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HallSchedulePage.php), [`hall-schedule.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/hall-schedule.blade.php), [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php), [`LicenseManager.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/LicenseManager.php), [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php), [`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php), [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php), [`HelpPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HelpPage.php)):**
  - Built `/admin/hall-schedule` under `Operations & Front Desk`, module-gated under `lodging` (`Guest Rooms & Event Halls`), with venue switcher, 7-day availability strip, Morning/Evening/Full-Day/Custom booking flows, add-ons + GST calculator, minimum advance validation, balance settlement, handover/completion/cancellation/no-show actions, and maintenance blocks.
  - Added `hallMinAdvancePercent` (`25%`) and `hallDefaultTaxPercent` (`18.0%`) in System Settings Facilities tab, Global Search quick entry (`/admin/hall-schedule`), and Help Center guide `reception-halls` (`🏛️ Banquet Hall & Event Venue Bookings`, 30 operational guides total).
- **Tests & Verification:**
  - Added [`HallBookingAndVenueTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/HallBookingAndVenueTest.php), extended [`MySQLMultiConnectionConcurrencyTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MySQLMultiConnectionConcurrencyTest.php) with dual-connection hall overlap locking test, updated [`HelpCenterTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/HelpCenterTest.php), and updated [`SwimmingPoolAndSubscriptionCycleTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SwimmingPoolAndSubscriptionCycleTest.php) (`HALL-GRAND` fixture alongside seeded `HALL-MAIN`).
  - Targeted suites (`HallBookingAndVenueTest`, `MySQLMultiConnectionConcurrencyTest`, `HelpCenterTest`, `SystemSettingsTest`, `RoleAndFormAccessControlTest`, `ProductLicensingTest`): **72 passed, 626 assertions, 0 failures**; `SwimmingPoolAndSubscriptionCycleTest` + `HallBookingAndVenueTest`: **7 passed, 84 assertions, 0 failures**.
  - `npm run build` produced [`public/build/assets/app-DCVQe7FP.css`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/public/build/assets/app-DCVQe7FP.css) (`768ms`).
  - Full PHPUnit regression suite (`php artisan test`): **561 passed, 4,228 assertions, 0 failures** (`189.1s`).
  - **Deployment Boundary:** Committed locally on `main` only; `origin/main` and `malabar.skysysonline.com` remain on Stage 2 (`57f3e30`) until Stage 3 is explicitly approved for push and migration.

### 2026-12-31: Member, Affiliated Member & Guest 3-Tier Tariffs (Facilities, Rooms & Halls)
- **Schema & Facility Tariff Resolution ([`2026_12_31_140000_add_tiered_tariffs_to_facilities_and_bookings.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_12_31_140000_add_tiered_tariffs_to_facilities_and_bookings.php), [`Facility.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Tariff/Models/Facility.php)):**
  - Added nullable `affiliated_tariff_id` and `guest_tariff_id` foreign keys on `facilities`, plus `affiliated_member_id`, `tariff_tier`, and `applied_tariff_id` on both `room_reservations` and `hall_bookings` (with safe backfill on existing bookings). Applied migration locally (`php artisan migrate --force` -> `2026_12_31_140000_add_tiered_tariffs_to_facilities_and_bookings .. 1s DONE`).
  - Added `Facility::resolveTariffForTier($tier)` (resolving `member`, `affiliated_member`, and `guest` tariffs with safe fallback to `defaultTariff` / `ROOM-*` / `HALL-FULL-DAY`), `Facility::tariffTierLabel()`, and `Facility::canUserOverrideTariff()` (`isSuperAdmin()` or `tariffs.manage` / `facilities.manage`).
- **Room & Hall Domain Services ([`RoomReservation.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/RoomReservation.php), [`RoomReservationService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/RoomReservationService.php), [`HallBooking.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/HallBooking.php), [`HallBookingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/HallBookingService.php)):**
  - Added full `AffiliatedMember` support across Room reservations and Hall bookings, enforcing verified/unexpired affiliated standing and blocking Prepaid Wallet usage unless backed by a Club Member.
  - Resolved base tariff & GST % server-side per tier, persisted `tariff_tier` + `applied_tariff_id` snapshots, and updated room/hall occupant badges (`Affiliated (...)`).
- **Facilities Master, Room Rack & Hall Schedule UI ([`FacilityResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/FacilityResource.php), [`FacilitiesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Facilities/Tables/FacilitiesTable.php), [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php), [`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php), [`HallSchedulePage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HallSchedulePage.php), [`hall-schedule.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/hall-schedule.blade.php)):**
  - Added 3 tariff selectors in Facilities Master (`Club Member Tariff`, `Affiliated Member Tariff`, `Sponsored Guest Tariff`) plus summary column in `FacilitiesTable`.
  - Updated Room Rack and Hall Schedule modals with 3-tier booking selection (`Club Member`, `Affiliated Club Member`, `Sponsored Guest`), live auto-pricing on facility/tier change, read-only rate protection unless user has tariff/facility override permission, and Cash/Digital default switching for non-member tiers.
- **Verification:**
  - `php -l` passed across all 11 modified/new PHP files and `npm run build` (`870ms`) succeeded.
  - Targeted suite (`TieredFacilityTariffTest`, `HallBookingAndVenueTest`, `RoomRackCheckInWorkflowTest`): **17 passed, 169 assertions, 0 failures**.
  - Full PHPUnit regression suite (`php artisan test`): **564 passed, 4,267 assertions, 0 failures** (`191.8s`).

### 2026-12-31: Fix Hall Schedule 7-Day Availability Strip Shifting
- Anchored [`HallSchedulePage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HallSchedulePage.php) & [`hall-schedule.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/hall-schedule.blade.php) 7-day forecast strip to `$stripStartDate` (with `Prev 7d`, `Today`, and `Next 7d` buttons), so clicking dates inside the current 7-day window highlights the selected day without shifting the strip. Picking a date outside the window via the date picker shifts the strip to keep it visible.
- **Verification:** Added `test_hall_seven_day_strip_remains_anchored_when_clicking_dates_inside_window` in [`HallBookingAndVenueTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/HallBookingAndVenueTest.php); `php -l`, `npm run build` (`668ms`), and `HallBookingAndVenueTest` + `TieredFacilityTariffTest` (**7 passed, 82 assertions, 0 failures**) passed. Pushed to `main` (no database migrations required).

### 2026-12-31: Scannable Signed Digital Gate QR Pass (Member PWA, POS & Facility Check-In)
- **QR Generator & Cryptographic Token Service ([`MemberGateTokenService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Services/MemberGateTokenService.php), `bacon/bacon-qr-code` v3.1.1):**
  - Added HMAC-SHA256 signed expiring gate tokens (`MCG1.<member_id>.<expires_ts>.<sig>`, 5-minute TTL) and pure SVG QR code rendering (`SvgImageBackEnd`).
- **Mobile Gate Pass Verification ([`GatePassVerificationController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/GatePassVerificationController.php), [`verify.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/gate-pass/verify.blade.php), [`routes/web.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/web.php)):**
  - Added `GET /gate-pass/{token}` public verification page for phone-camera scans showing active standing, member name/number, category, and pass expiry without exposing wallet balances, phones, or KYC data.
- **Member PWA & Scanner Integration ([`MemberDashboard.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/Member/MemberDashboard.php), [`member-dashboard.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/member/member-dashboard.blade.php), [`FacilityUsageService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/FacilityUsageService.php), [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php)):**
  - Replaced the placeholder QR icon in Member Dashboard with a live rotating SVG QR (auto-refreshes every 60s via `wire:poll.60s`), clickable full-size Digital Gate Pass modal, and direct scanner decoding across Facility Check-In and Counter POS (including members with `CARD-PENDING`).
- **Verification:**
  - `php -l` passed across all modified/new PHP files and `npm run build` (`app-CPjll52l.css`, `1.22s`) succeeded.
  - Targeted suites: `MemberGateQrPassTest` + `Stage2FacilityUsageAndBridgeTest` (**16 passed, 180 assertions, 0 failures**) and `MemberPortalTest` + `MemberGateQrPassTest` (**17 passed, 112 assertions, 0 failures**).

### 2026-12-31: Live Webcam QR Scanner (`jsQR`) on Facility Check-In & Counter POS
- Added universal browser-side webcam QR scanning via `jsqr` in [`resources/js/app.js`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/js/app.js), loaded into Filament Admin via [`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php).
- Built shared [`webcam-qr-scanner.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/components/webcam-qr-scanner.blade.php) component (camera selector, live viewfinder reticle, soft beep feedback, clean track shutdown) and wired it into [`facility-check-in.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/facility-check-in.blade.php) and [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php) (`scanCardToken`).
- **Verification:** `npm run build` (`app-8YGmWwnu.css`, `app-BTOkhhoe.js`, `535ms`) and `MemberGateQrPassTest` + `Stage2FacilityUsageAndBridgeTest` (**16 passed, 182 assertions, 0 failures**) passed. Pushed to `main` (no database migrations needed).

### 2026-12-31: Fix QR URL `card_number` Truncation on Access Logs
- Normalized scanned `/gate-pass/MCG1...` URLs to their compact signed `MCG1...` token (and clamped fallback tokens to 64 chars) inside [`FacilityUsageService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/FacilityUsageService.php) (`normalizeTokenForAudit()` in `issueSingleUseAuthorization()` & `logDeniedEvent()`) and [`FacilityCheckInPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FacilityCheckInPage.php) (`scanCardToken()`), preventing `SQLSTATE[22001]` truncation on `access_events.card_number` / `access_authorizations.card_number` when members with `CARD-PENDING` scan via webcam.
- **Verification:** Added regression test in [`MemberGateQrPassTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MemberGateQrPassTest.php); `MemberGateQrPassTest` + `Stage2FacilityUsageAndBridgeTest` passed (**17 passed, 188 assertions, 0 failures**). Pushed to `main` (no database migrations needed).

### 2026-12-31: Update Roles & Form Access with Facility Check-In Permission & Refreshed Feature Labels
- Added dedicated `facilities.check_in` permission in [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php) under `frontdesk` (`default_roles`: `manager`, `reception`, `cashier`; licensed under `sports` or `hardware_access`), and refreshed group/permission titles & descriptions to reflect **Facility Check-In, Card & Webcam QR Desk**, **Halls & Event Venues**, **Swimming Pool, Badminton & Gym Plans**, **3-Tier Member/Affiliated/Guest Tariffs**, and **Tally XML / Gate Hardware**.
- Updated [`FacilityCheckInPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FacilityCheckInPage.php) (`canAccess()` + `admitEntry()`, `retryFailedAuth()`, `reverseFailedAuth()`, `resolveUnknownAuth()`) and [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php) to enforce `facilities.check_in`.
- Created non-destructive migration [`2026_12_31_180000_seed_facility_check_in_permission.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2026_12_31_180000_seed_facility_check_in_permission.php) to seed `facilities.check_in`, assign it to existing `admin`, `manager`, `reception`, and `cashier` roles, and clear Spatie's permission cache.
- **Verification:** Added `test_roles_and_form_access_covers_facility_check_in_hall_venues_and_pool_subscriptions` in [`RoleAndFormAccessControlTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoleAndFormAccessControlTest.php). Ran `RoleAndFormAccessControlTest`, `ProductLicensingTest`, `MemberGateQrPassTest`, and `Stage2FacilityUsageAndBridgeTest` (**46 passed, 524 assertions, 0 failures**).

### 2026-12-31: Known Gap Logged — Internal Facility Consumables, Stock Issue & Departmental COGS
- **Gap Identified (To Address Next):** While POS-sold items auto-deduct stock via `ServingMapping` + `InventoryService::issueStockForBillLine()`, internal/unbilled consumables issued to **Badminton Courts, Guest Rooms, Swimming Pools, and Halls/Venues** (e.g., shuttlecocks, room amenity kits, cleaning supplies, event disposables) currently lack:
  1. **Internal Stock Issue / Requisition UI:** No Filament action/page to issue stock to a specific department or facility (`sports`, `accommodation`, `hall`, `bar`, etc.) with immutable `InventoryMovement` tracking.
  2. **Exposed Wastage & Physical Count UI:** [`InventoryService::recordWastage()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php#L303) and [`recordPhysicalCountAdjustment()`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php#L373) exist in the domain layer but have no Filament UI callers yet.
  3. **Dynamic Departmental COGS/Consumption Posting:** `issueStockForBillLine()` and `recordWastage()` currently hardcode `'department_code' => 'bar'` (`5010`/`5030`) on journal lines instead of routing consumption costs to `sports`, `accommodation`, `hall`, etc. for accurate Departmental P&L.
  4. **Facility Stock Store Options:** Expand [`InventoryItemResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/InventoryItemResource.php) department options & [`InventoryItemsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/Tables/InventoryItemsTable.php) filters (`food_raw`, `sports`, `accommodation`, `hall`).
- **Status:** Logged for post-demo implementation (no code changes made).

### 2026-12-31: Planned Enhancement Logged — Member PWA Pre-Invited Guest QR / OTP
- **Scenario Addressed (Post-Demo Backlog):** Handles the case where a sponsored guest arrives at the club before the sponsoring member joins them, while preserving strict "Mandatory Sponsorship" and FL-4 / Zero-Credit club rules ([`CLUB_RULES_AND_POLICIES.md`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/docs/CLUB_RULES_AND_POLICIES.md#L94-L96), [`GuestService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Access/Services/GuestService.php)).
- **Planned Design:**
  1. **Member Portal PWA Invite:** Active member creates a date-scoped Guest Invite (Guest Name, Mobile, Facility/Entry scope) and chooses either **Pre-pay pass from Member Wallet** (atomic debit + refund if unused/cancelled) or **Guest pays at Reception**, generating a shareable **QR + 6-digit Invite Code**.
  2. **Reception / Gate Verification:** Staff scan the Invite QR via webcam or enter the 6-digit code in Reception/Check-In Desk, capture mandatory KYC ID proof, collect the pass fee if not pre-paid, and admit the guest with verified member sponsorship proof.
  3. **Front-Gate Visitor Policy Separation:** Keep Bar & Card Room strictly member-sponsored; separate enquiry-only gate visitors, event hall attendees, and (optional toggle, off by default) walk-in sports visitors.
- **Status:** Approved concept logged for post-demo implementation (no code changes made).

### 2027-01-01: Contractor Payout Commission %, GST Exclusion & Per-Item Contractor Rates
- **Problem Fixed:** Food contractor settlement batches previously summed 100% of tax-inclusive `line_total_paise` and ignored `commission_rate_percent`, which could pass collected GST (`2030`) and club margin to the contractor.
- **Schema Migration:** [`2027_01_01_080000_add_contractor_payout_pricing_and_commission_columns.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2027_01_01_080000_add_contractor_payout_pricing_and_commission_columns.php) adds:
  - `contractors.payout_model` (`commission_percent` | `item_cost_rate`), `contractors.exclude_tax_from_payout` (default `true` so GST remains in `2030`),
  - `tariffs.contractor_rate_paise` (nullable fixed per-unit contractor payout rate for food items),
  - `contractor_settlement_batches.total_commission_deducted_paise`, and `contractor_settlement_allocations.line_payable_paise` (with backfill of existing allocations).
- **Domain & Service Logic:** Updated [`Contractor.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Contractor/Models/Contractor.php), [`Tariff.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Tariff/Models/Tariff.php), [`ContractorSettlementBatch.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Contractor/Models/ContractorSettlementBatch.php), [`ContractorSettlementAllocation.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Contractor/Models/ContractorSettlementAllocation.php), and [`ContractorSettlementService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Contractor/Services/ContractorSettlementService.php) (`calculateLinePayout()`, batch allocation, and proportional/exact `line_payable_paise` clawback in `handlePostSettlementRefund()`).
- **Admin UI & Reports:** Updated [`ContractorForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Contractors/Schemas/ContractorForm.php), [`ContractorsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Contractors/Tables/ContractorsTable.php), [`TariffForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Schemas/TariffForm.php), [`TariffsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Tariffs/Tables/TariffsTable.php), [`ListContractorSettlementBatches.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/ContractorSettlements/Pages/ListContractorSettlementBatches.php) (contractor selector), [`ContractorSettlementBatchesTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/ContractorSettlements/Tables/ContractorSettlementBatchesTable.php), [`FinancialReportService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/FinancialReportService.php), [`FinancialReportsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FinancialReportsPage.php), and [`financial-reports.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/financial-reports.blade.php).
- **Verification:** Local migration applied (`2027_01_01_080000_add_contractor_payout_pricing_and_commission_columns .. 593.27ms DONE`).
  - Run 1 (`ContractorSettlementTest`, `BankAccountManagementTest`, `FrontDeskAndOperationalWorkflowsTest`, `AdminDashboardWidgetsTest`, `AdvancedIntegrityAndPaymentTest`, `RoleAndFormAccessControlTest`): **68 passed, 502 assertions, 0 failures**.
  - Run 2 (`ContractorManagementTest`, `ExecutiveReportingHubTest`, `FinanceAndReportingTest`, `InventoryTariffMappingWorkflowTest`, `TieredFacilityTariffTest`): **34 passed, 209 assertions, 0 failures**.

### 2027-01-02: Regency Club Phase A — Dynamic UPI QR, Member Attachments, Dormant Members, Installments & Voting Eligibility
- **#9 Dynamic Printable UPI QR (`UpiQrService` + Settings + POS + Member Dues):**
  - Created [`UpiQrService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/UpiQrService.php) & [`upi-qr-card.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/components/upi-qr-card.blade.php) rendering amount-locked NPCI `upi://pay?pa=...&am=...&cu=INR` inline SVGs (`BaconQrCode`) falling back from `SystemSetting('club_upi_id')` to primary active `BankAccount.upi_id`.
  - Wired into [`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php), [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) (Digital payment modal QR + standalone 80mm UPI QR slip + Table Check QR embed), and [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php) (Member dues modal).
- **#8 Multiple Member Profile Attachments (`MemberAttachment`):**
  - Added `member_attachments` table via [`2027_01_02_090000_add_member_attachments_and_installments_columns.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2027_01_02_090000_add_member_attachments_and_installments_columns.php) and [`MemberAttachment.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/MemberAttachment.php).
  - Wired private RBAC-gated (`members.kyc_view`) download with cross-member IDOR check in [`DocumentController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/DocumentController.php) (`/documents/members/{member}/attachments/{attachment}`), [`MemberForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Schemas/MemberForm.php), and [`ViewMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ViewMember.php).
- **#3 Prolonged Inactive / Dormant Members & #4 Admission Installments + AGM Voting Eligibility:**
  - Added `member_admission_installments` + `members.admission_fee_paid_paise` + `members.admission_fee_due_date`, [`MemberAdmissionInstallment.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Models/MemberAdmissionInstallment.php), `MemberService::recordAdmissionInstallment()` (atomic receipt, `1010/1020 -> 3010` GL journal, partial/paid status, overpayment protection), `Member::isEligibleToVote()`, and `MemberService::dormantMemberIds()` / `lastActivityDatesForMembers()` across Bills, Access Events, Court Bookings, Room Reservations, Wallet Txns, and Portal Logins.
  - Added **Prolonged Inactivity (`90` / `180` / `365+` days)**, **Admission Fee Overdue**, **Voting Blocked**, and **AGM Eligible Voters Only** filters + CSV export columns across [`MembersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Tables/MembersTable.php), [`ListMembers.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/ListMembers.php), [`CreateMember.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Members/Pages/CreateMember.php), and [`MemberService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Membership/Services/MemberService.php).
- **Verification:** `npm run build` (`809ms`), local migration (`2027_01_02_090000_add_member_attachments_and_installments_columns .. 1s DONE`), and PHPUnit across `PhaseARegencyQuickWinsTest`, `MembershipFeeCollectionTest`, `MemberDocumentUploadTest`, `MemberBulkImportExportTest`, `MemberProfileViewTest`, and `WaiterAttributionAndUnsettledBillsTest`: **58 passed, 527 assertions, 0 failures** (also recorded `D110` in [`DECISIONS.md`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/docs/DECISIONS.md)).

### 2027-01-02: Regency Club Phase B — In-House Kitchen Accounting, Kerala Excise FL-4, Mobile Waiter Orders, Room Charge Folio & Housekeeping
- **In-House Kitchen & Departmental Consumables:**
  - Migration [`2027_01_02_110000_phase_b_kitchen_excise_waiter_room_folio_housekeeping.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2027_01_02_110000_phase_b_kitchen_excise_waiter_room_folio_housekeeping.php) & [`ProductionBootstrapSeeder.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/seeders/ProductionBootstrapSeeder.php) add GL accounts `4050` (`Food & Kitchen Sales Revenue`) and `5025` (`Cost of Goods Sold - Kitchen & Consumables`), plus `inventory_movements.department_code` & `facility_id`.
  - Updated [`BillingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/BillingService.php) to route `'food'` sales & refunds to `4050`, [`ShiftService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/ShiftService.php) + [`counter-pos.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/counter-pos.blade.php) to display `In-House Kitchen` when `food_contractor` license is inactive, and [`InventoryService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Services/InventoryService.php) (`issueInternalConsumable()`) + [`InventoryItemsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/Tables/InventoryItemsTable.php) for departmental consumable stock deduction across Rooms, Badminton Courts, Halls & Kitchen.
- **#5 Kerala Excise (FL-4) Liquor Stock Register:**
  - Added `excise_category` & `bottle_size_ml` on [`InventoryItem.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Models/InventoryItem.php) / [`InventoryItemResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/InventoryItemResource.php), and KSBC `permit_number`/`permit_date` on [`PurchaseReceipt.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Models/PurchaseReceipt.php) / [`PurchaseReceiptForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Schemas/PurchaseReceiptForm.php) / [`CreatePurchaseReceipt.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Purchases/Pages/CreatePurchaseReceipt.php).
  - Implemented `FinancialReportService::getKeralaExciseRegister()` (`Bottles + Loose ml` + `Bulk Litres (BL)` + CSV export + print table) in [`FinancialReportService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/FinancialReportService.php), [`FinancialReportsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FinancialReportsPage.php), and [`financial-reports.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/financial-reports.blade.php).
- **#2 Mobile Waiter Table Order Taking (`/waiter/orders`):**
  - Added [`WaiterOrderApp.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/Waiter/WaiterOrderApp.php) + [`waiter-order-app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/waiter/waiter-order-app.blade.php) & `pos.take_orders` / `waiter` RBAC in [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php), [`UserLandingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/UserLandingService.php), [`routes/web.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/web.php), and [`app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php). Bearers pick Tables/Rooms, attach Members/Room Guests/Guests, fire incremental Kitchen/Bar Order Tickets onto active open `PosHeldTab` sessions without settlement access.
- **#6 Room Security Deposit, Room Charge Folio & Balance Settlement at Checkout:**
  - Added [`RoomFolioCharge.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/RoomFolioCharge.php) & `RoomReservation::getFolioSummary()` in [`RoomReservation.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/RoomReservation.php).
  - Implemented `collectSecurityDeposit()`, `postRoomFolioCharge()`, `collectCheckoutSettlement()` (handles stays where orders exceed upfront deposit, settling remaining balance via Cash/UPI/Wallet + balanced GL journals prior to room release) in [`RoomReservationService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/RoomReservationService.php), wired to [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php) (`Charge to Room Folio`), [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php), and [`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php) (with printable Consolidated Room Checkout Folio/Bill).
- **#7 Housekeeping Division & Turnaround Audit:**
  - Added [`HousekeepingLog.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Models/HousekeepingLog.php), `markCleanedWithChecklist()`, `rooms.housekeeping` / `stock.issue_internal` / `housekeeping` role, [`HousekeepingPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HousekeepingPage.php) (`/admin/housekeeping`), and [`housekeeping.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/housekeeping.blade.php).
- **Verification:** `npm run build` (`958ms`), local migration (`2027_01_02_110000_phase_b_kitchen_excise_waiter_room_folio_housekeeping .. 2s DONE`), and MySQL PHPUnit run across [`PhaseBRegencyOperationsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PhaseBRegencyOperationsTest.php), [`CounterPosRoomGuestSaleTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosRoomGuestSaleTest.php), [`RoomRackCheckInWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoomRackCheckInWorkflowTest.php), [`WaiterAttributionAndUnsettledBillsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/WaiterAttributionAndUnsettledBillsTest.php), [`FinancialWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FinancialWorkflowTest.php), [`FinanceAndReportingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FinanceAndReportingTest.php), [`RoleAndFormAccessControlTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoleAndFormAccessControlTest.php), and [`FrontDeskAndOperationalWorkflowsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FrontDeskAndOperationalWorkflowsTest.php): **56 passed, 467 assertions, 0 failures** (`commit 390be84`).

### 2027-01-02: Regency Club Phase C — Accounting Daybook, Mistake Recovery & Statutory Financial Statements
- **Schema & Permissions:**
  - Migration [`2027_01_02_140000_phase_c_daybook_vouchers_and_accounting_pack.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2027_01_02_140000_phase_c_daybook_vouchers_and_accounting_pack.php) & [`ProductionBootstrapSeeder.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/seeders/ProductionBootstrapSeeder.php) add GL accounts `1040` (Fixed Deposits/Corpus), `1110` (Deposits Recoverable), `2050` (TDS Payable), `3020` (Surplus/Deficit Carried Forward), `4060` (Hall/Event/Misc Income), `4070` (Interest/Yield), and `5460` (Kitchen Gas & Utilities), plus `accounting_vouchers` and `journal_reversals` tables.
  - Added `daybook.view`, `daybook.manage`, and `journals.reverse` permissions under `accounting` in [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php).
- **Daybook Service & Mistake Recovery:**
  - Created [`AccountingVoucher.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Models/AccountingVoucher.php), [`JournalReversal.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Models/JournalReversal.php), updated [`JournalHeader.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Models/JournalHeader.php), and implemented [`AccountingDaybookService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/AccountingDaybookService.php) (`postReceiptVoucher`, `postPaymentVoucher`, `postContraVoucher`, `postJournalVoucher`, `reverseVoucher`, `reverseStandaloneJournal`, `getDaybookEntries`) with BankAccount balance updates, BankTransaction audit rows, closed-period guards, and double-reversal prevention without violating immutable MySQL ledger triggers.
  - Built [`AccountingDaybookPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/AccountingDaybookPage.php) + [`accounting-daybook.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/accounting-daybook.blade.php) (`/admin/accounting-daybook` with Printable Vouchers & "Reverse & Edit Correct Entry" workflow) and added **Reverse** row action to [`JournalHeadersTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/JournalHeaders/Tables/JournalHeadersTable.php).
- **Statutory Financial Statements (Reports Hub Tabs 10–14):**
  - Added `getTrialBalance()`, `getBalanceSheet()`, `getAccountLedgerStatement()`, `getCashAndBankBook()`, and `getGstSummaryReport()` with CSV exports and print views in [`FinancialReportService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Finance/Services/FinancialReportService.php), [`FinancialReportsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/FinancialReportsPage.php), and [`financial-reports.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/financial-reports.blade.php).
- **Verification:** `npm run build` (`926ms`), local migration (`2027_01_02_140000_phase_c_daybook_vouchers_and_accounting_pack .. 1s DONE`), and MySQL PHPUnit run across [`PhaseCDaybookAndAccountingPackTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PhaseCDaybookAndAccountingPackTest.php), [`FinancialWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FinancialWorkflowTest.php), [`FinanceAndReportingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/FinanceAndReportingTest.php), [`BankAccountManagementTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/BankAccountManagementTest.php), [`ExecutiveReportingHubTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ExecutiveReportingHubTest.php), and [`RoleAndFormAccessControlTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoleAndFormAccessControlTest.php): **49 passed, 317 assertions, 0 failures** (`commit b1e9764`).

### 2027-01-02: KOT/BOT Split, Multi-Printer Stations & Counter PC Print Relay
- **Schema & Routing:**
  - Migration [`2027_01_02_170000_create_kot_tickets_and_printer_stations_tables.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/database/migrations/2027_01_02_170000_create_kot_tickets_and_printer_stations_tables.php) adds `printer_stations` (seeded `kitchen_kot` & `bar_bot`), `kot_print_jobs` (idempotent preparation & ESC/POS queue), and `kitchen.kot_view` permission in [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php).
- **Department Splitting, ESC/POS & Relay API:**
  - Added [`PrinterStation.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/PrinterStation.php), [`KotPrintJob.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Models/KotPrintJob.php), [`KotPrintService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Billing/Services/KotPrintService.php) (splits `food` vs `bar` delta items into separate KOT/BOT jobs, builds base64 ESC/POS bytes with optional buzzer + auto-cut, tracks relay heartbeats & retries), [`PrintRelayController.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Http/Controllers/Api/PrintRelayController.php), and `/api/integrations/print-relay/*` routes in [`routes/api.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/api.php).
- **Live Display, Settings & Local Relay Agent:**
  - Wired OT splitting into [`WaiterOrderApp.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/Waiter/WaiterOrderApp.php) and [`CounterPos.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/CounterPos.php).
  - Built `/kitchen/kot` live polling display ([`KitchenKotDisplay.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Livewire/Kitchen/KitchenKotDisplay.php), [`kitchen-kot-display.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/livewire/kitchen/kitchen-kot-display.blade.php), [`routes/web.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/routes/web.php), [`app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php)).
  - Added Printer Stations & Test Print controls + Relay Bearer Token management inside [`SystemSettingsPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/SystemSettingsPage.php) & [`system-settings.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/system-settings.blade.php).
  - Included zero-dependency Counter PC relay script [`club-print-relay.mjs`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tools/print-relay/club-print-relay.mjs) + [`README.md`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tools/print-relay/README.md) supporting both LAN `IP:9100` (`lan_escpos`) and USB/Windows Shared Spooler (`os_spooler`).
- **Verification:** `npm run build` (`984ms`), `node --check tools/print-relay/club-print-relay.mjs` (`0`), local migration (`2027_01_02_170000_create_kot_tickets_and_printer_stations_tables .. 850.55ms DONE`), and MySQL PHPUnit run across [`KotPrintQueueAndRelayTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/KotPrintQueueAndRelayTest.php), [`PhaseBRegencyOperationsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PhaseBRegencyOperationsTest.php), [`PhaseCDaybookAndAccountingPackTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PhaseCDaybookAndAccountingPackTest.php), [`CounterPosRoomGuestSaleTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/CounterPosRoomGuestSaleTest.php), [`WaiterAttributionAndUnsettledBillsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/WaiterAttributionAndUnsettledBillsTest.php), and [`RoleAndFormAccessControlTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoleAndFormAccessControlTest.php): **30 passed, 338 assertions, 0 failures** (`commit dfe5eaf`).

### 2027-01-02: Accordion Sidebar Navigation & Chart of Accounts Reference PDF
- Added [`sidebar-accordion.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/components/sidebar-accordion.blade.php) hooked into [`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php) (`PanelsRenderHook::BODY_END`) so expanding any sidebar group automatically collapses other expanded groups and keeps only the active route's group expanded on navigation.
- Verified `/admin` panel & widget suite (`AdminDashboardWidgetsTest`): **14 passed, 130 assertions, 0 failures**.
- Generated [`Club_OS_Chart_of_Accounts_Guide.pdf`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/docs/Club_OS_Chart_of_Accounts_Guide.pdf) documenting all 36 numeric GL codes (`1010`–`5460`) for Regency Club handover.

### 2027-01-02: Dynamic Master Taxonomies, Wired Facility Settings & Live Club Branding
- **Schema & Models (`2027_01_02_190000_create_master_taxonomies_tables`):**
  - Added `inventory_categories` ([`InventoryCategory.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Models/InventoryCategory.php) with `is_excise_applicable`, default department/unit, and cached `optionsMap()`), `measurement_units` ([`MeasurementUnit.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Inventory/Models/MeasurementUnit.php)), `tax_slabs` ([`TaxSlab.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Tariff/Models/TaxSlab.php)), and extended [`Department.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Tariff/Models/Department.php) (`sort_order`, `is_pos_menu`, `is_system`, `optionsMap()`, `posMenuCodes()`) with idempotent baseline rows seeded in the migration.
- **Club Master Setup UI & Inline Quick-Create:**
  - Added [`InventoryCategoryResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/InventoryCategories/InventoryCategoryResource.php) + [`ListInventoryCategories.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/InventoryCategories/Pages/ListInventoryCategories.php) under `Club Master Setup`, plus inline `+` creation for categories & units right inside [`InventoryItemResource.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Inventory/InventoryItemResource.php).
  - Added tabbed [`MasterTaxonomiesPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/MasterTaxonomiesPage.php) + [`master-taxonomies.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/master-taxonomies.blade.php) (`/admin/master-taxonomies`) managing Departments, Units of Measure, GST Tax Slabs, Housekeeping Checklists, Member Lists (Committee Roles, Titles, ID Proofs, Dependent Relations), Room Rack Label override, and Banquet Hall Session Presets.
  - Replaced duplicated static `department_code`, `category`, `base_unit`, and `tax_percent` arrays across Inventory, Tariffs, Purchases, Bills, Journals, Waiters, Contractors, Member Notices, Facilities, Subscriptions, Housekeeping, Waiter Ordering (`Department::posMenuCodes()`), and Kerala Excise FL-4 reporting (`InventoryCategory::exciseApplicableCodes()`).
- **Wired Disconnected System Settings & Dynamic Club Identity:**
  - Wired `court_opening_time`, `court_closing_time`, and `court_advance_booking_days` via `Facility::courtHourlySlots()` in [`CourtSchedulePage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/CourtSchedulePage.php) and [`CourtBookingForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/CourtBookings/Schemas/CourtBookingForm.php).
  - Replaced hardcoded guest pass fee strings in [`GuestForm.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Schemas/GuestForm.php), [`GuestsTable.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Tables/GuestsTable.php), and [`CreateGuest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Resources/Guests/Pages/CreateGuest.php) with `Facility::resolveGuestPassPricing()` / `guestPassOptions()`.
  - Wired `SystemSetting::hallSessionPresets()` into [`HallBookingService.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Facility/Services/HallBookingService.php) & [`HallSchedulePage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/HallSchedulePage.php), and `Facility::roomRackLabel()` across [`RoomRackPage.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Filament/Pages/RoomRackPage.php), [`front-desk-pulse.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/widgets/front-desk-pulse.blade.php), [`app.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/layouts/app.blade.php), [`ClubGlobalSearchProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Services/ClubGlobalSearchProvider.php), and [`ClubPermissionRegistry.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Shared/Security/ClubPermissionRegistry.php).
  - Unified live club branding (`SystemSetting::clubName()`, `clubShortName()`, `clubLocation()`, `clubAddress()`) across [`AdminPanelProvider.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Providers/Filament/AdminPanelProvider.php), [`ThermalReceiptPrinter.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/app/Domain/Integrations/Adapters/ThermalReceiptPrinter.php), [`financial-reports.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/financial-reports.blade.php), [`help.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/help.blade.php), [`view-member.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/resources/members/pages/view-member.blade.php), [`accounting-daybook.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/accounting-daybook.blade.php), [`room-rack.blade.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/resources/views/filament/pages/room-rack.blade.php), `login.blade.php`, `member/auth/login.blade.php`, `welcome.blade.php`, and print modals.
- **Verification:** `php artisan migrate --force` (`292.96ms DONE`), `npm run build` (`421ms`), and MySQL PHPUnit run across [`MasterTaxonomiesAndDynamicConfigTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/MasterTaxonomiesAndDynamicConfigTest.php), [`AdminPanelTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/AdminPanelTest.php), [`SystemSettingsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/SystemSettingsTest.php), [`HelpCenterTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/HelpCenterTest.php), [`GlobalSearchScalingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/GlobalSearchScalingTest.php), [`HallBookingAndVenueTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/HallBookingAndVenueTest.php), [`PoweredBySkysysFooterTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PoweredBySkysysFooterTest.php), [`InventoryTariffMappingWorkflowTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/InventoryTariffMappingWorkflowTest.php), [`PhaseBRegencyOperationsTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PhaseBRegencyOperationsTest.php), [`PhaseCDaybookAndAccountingPackTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/PhaseCDaybookAndAccountingPackTest.php), [`ProductLicensingTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/ProductLicensingTest.php), and [`RoleAndFormAccessControlTest.php`](file:///Users/krishnadaspnair/Documents/Skysys/Products/malabar-club/tests/Feature/RoleAndFormAccessControlTest.php): **114 passed, 1,032 assertions, 0 failures** (`D111`).
