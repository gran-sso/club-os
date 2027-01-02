# Club OS Counter PC Local Print Relay

Auto-prints split **Kitchen KOT (`food`)** and **Bar BOT (`bar`)** tickets from mobile Waiters (`/waiter/orders`) and Counter POS (`/pos`) to local **LAN Thermal Printers (`IP:9100`)** or **USB / Windows Shared Printers** connected to the Counter PC.

## Quick Setup on the Club Counter PC

1. Install **Node.js 18+** on the Counter PC.
2. In Club OS Admin → **System Settings → Hardware & Turnstiles**, configure your Kitchen / Bar printer station:
   - Choose **`Direct LAN / Wi-Fi Thermal Printer (IP:9100)`** and enter the Kitchen printer IP (e.g. `192.168.1.50`, port `9100`), **or**
   - Choose **`USB / Shared Windows Printer Spooler`** and enter the Windows/CUPS printer name (e.g. `\\COUNTER-PC\KITCHEN_KOT` for shared raw USB printing or `EPSON TM-T82`).
3. Copy the **Counter PC Print Relay Bearer Token** shown in that same panel.
4. Start the relay on the Counter PC:

### Windows (PowerShell)
```powershell
$env:CLUB_OS_URL="https://malabar.skysysonline.com"
$env:PRINT_RELAY_TOKEN="prn_your_token_here"
node tools/print-relay/club-print-relay.mjs
```

### macOS / Linux
```bash
CLUB_OS_URL="https://malabar.skysysonline.com" PRINT_RELAY_TOKEN="prn_your_token_here" node tools/print-relay/club-print-relay.mjs
```

Click **Send Test Print** inside System Settings to confirm paper cut & buzzer!
