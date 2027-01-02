<?php

namespace App\Domain\Billing\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PrinterStation extends Model
{
    use HasFactory;

    public const MODE_BROWSER_KIOSK = 'browser_kiosk';
    public const MODE_LAN_ESCPOS = 'lan_escpos';
    public const MODE_OS_SPOOLER = 'os_spooler';

    protected $table = 'printer_stations';

    protected $fillable = [
        'code',
        'name',
        'station_type',
        'department_codes',
        'connection_mode',
        'printer_ip',
        'printer_port',
        'os_printer_name',
        'paper_width_mm',
        'copies',
        'beep_on_print',
        'auto_cut',
        'is_active',
        'last_heartbeat_at',
        'last_error',
    ];

    protected $casts = [
        'department_codes' => 'array',
        'printer_port' => 'integer',
        'paper_width_mm' => 'integer',
        'copies' => 'integer',
        'beep_on_print' => 'boolean',
        'auto_cut' => 'boolean',
        'is_active' => 'boolean',
        'last_heartbeat_at' => 'datetime',
    ];

    public function printJobs(): HasMany
    {
        return $this->hasMany(KotPrintJob::class, 'printer_station_id');
    }

    public function usesRelayAgent(): bool
    {
        return in_array($this->connection_mode, [self::MODE_LAN_ESCPOS, self::MODE_OS_SPOOLER], true);
    }

    public function isRelayOnline(int $thresholdSeconds = 60): bool
    {
        if (! $this->usesRelayAgent()) {
            return true;
        }

        return $this->last_heartbeat_at !== null
            && $this->last_heartbeat_at->greaterThanOrEqualTo(now()->subSeconds($thresholdSeconds));
    }

    public static function connectionModeOptions(): array
    {
        return [
            self::MODE_BROWSER_KIOSK => 'Live Browser Display / Chrome Kiosk (--kiosk-printing)',
            self::MODE_LAN_ESCPOS => 'Direct LAN / Wi-Fi Thermal Printer (IP:9100 via Counter PC Relay)',
            self::MODE_OS_SPOOLER => 'USB / Shared Windows Printer Spooler (via Counter PC Relay)',
        ];
    }
}
