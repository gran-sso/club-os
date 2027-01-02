#!/usr/bin/env node
/**
 * Club OS Counter PC Local Print Relay
 * Supports:
 *  - lan_escpos : Raw TCP socket on port 9100 to Kitchen / Bar Ethernet or Wi-Fi thermal printers
 *  - os_spooler : Counter PC local USB / Windows Shared Printer / CUPS queue
 *
 * Usage:
 *   CLUB_OS_URL=https://malabar.skysysonline.com PRINT_RELAY_TOKEN=prn_xxx node tools/print-relay/club-print-relay.mjs
 */

import net from 'node:net';
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';

const execFileAsync = promisify(execFile);

const BASE_URL = (process.env.CLUB_OS_URL || 'http://127.0.0.1:8000').replace(/\/+$/, '');
const RELAY_TOKEN = (process.env.PRINT_RELAY_TOKEN || '').trim();
const POLL_MS = Math.max(1000, Number(process.env.POLL_INTERVAL_MS || 2500));

if (!RELAY_TOKEN) {
  console.error('ERROR: Set PRINT_RELAY_TOKEN environment variable from Admin -> System Settings -> Hardware.');
  process.exit(1);
}

async function apiFetch(route, options = {}) {
  const res = await fetch(`${BASE_URL}/api/integrations/print-relay${route}`, {
    ...options,
    headers: {
      'Accept': 'application/json',
      'Content-Type': 'application/json',
      'Authorization': `Bearer ${RELAY_TOKEN}`,
      ...(options.headers || {}),
    },
  });
  if (!res.ok) {
    const body = await res.text();
    throw new Error(`HTTP ${res.status}: ${body.slice(0, 200)}`);
  }
  return res.json();
}

function sendRawTcpEscPos(ip, port, buffer, timeoutMs = 4000) {
  return new Promise((resolve, reject) => {
    const socket = new net.Socket();
    let settled = false;

    const finish = (err) => {
      if (settled) return;
      settled = true;
      socket.destroy();
      if (err) reject(err);
      else resolve();
    };

    socket.setTimeout(timeoutMs);
    socket.on('timeout', () => finish(new Error(`TCP timeout connecting to ${ip}:${port}`)));
    socket.on('error', (err) => finish(err));

    socket.connect(port, ip, () => {
      socket.write(buffer, () => {
        socket.end();
        finish(null);
      });
    });
  });
}

async function sendOsSpooler(printerName, rawBuffer, renderedText) {
  const tmpFile = path.join(os.tmpdir(), `club-kot-${Date.now()}-${Math.random().toString(36).slice(2, 7)}.bin`);
  await fs.writeFile(tmpFile, rawBuffer);

  try {
    if (process.platform === 'win32') {
      if (printerName.startsWith('\\\\')) {
        await execFileAsync('cmd.exe', ['/c', 'copy', '/b', tmpFile, printerName]);
      } else {
        const txtFile = `${tmpFile}.txt`;
        await fs.writeFile(txtFile, renderedText, 'utf8');
        try {
          await execFileAsync('powershell.exe', [
            '-NoProfile',
            '-Command',
            `Get-Content -Raw -LiteralPath '${txtFile}' | Out-Printer -Name '${printerName.replace(/'/g, "''")}'`,
          ]);
        } finally {
          await fs.unlink(txtFile).catch(() => {});
        }
      }
    } else {
      await execFileAsync('lp', ['-d', printerName, '-o', 'raw', tmpFile]);
    }
  } finally {
    await fs.unlink(tmpFile).catch(() => {});
  }
}

async function processJob(job) {
  const copies = Math.max(1, Number(job.copies || 1));
  const rawBuffer = Buffer.from(job.escpos_base64 || '', 'base64');

  for (let i = 0; i < copies; i++) {
    if (job.connection_mode === 'lan_escpos') {
      if (!job.printer_ip) throw new Error('Missing printer_ip for LAN station.');
      await sendRawTcpEscPos(job.printer_ip, Number(job.printer_port || 9100), rawBuffer);
    } else if (job.connection_mode === 'os_spooler') {
      if (!job.os_printer_name) throw new Error('Missing os_printer_name for USB/Windows Spooler station.');
      await sendOsSpooler(job.os_printer_name, rawBuffer, job.rendered_text || '');
    }
  }
}

async function tick() {
  try {
    const data = await apiFetch('/pending?limit=20');
    for (const job of data.jobs || []) {
      try {
        await processJob(job);
        await apiFetch('/ack', {
          method: 'POST',
          body: JSON.stringify({ job_id: job.job_id, status: 'printed' }),
        });
        console.log(`[PRINTED] ${job.job_number} -> ${job.station_name}`);
      } catch (printErr) {
        console.error(`[FAILED] ${job.job_number}:`, printErr.message);
        await apiFetch('/ack', {
          method: 'POST',
          body: JSON.stringify({
            job_id: job.job_id,
            status: 'failed',
            error_message: printErr.message.slice(0, 220),
          }),
        }).catch(() => {});
      }
    }
  } catch (err) {
    console.error('[RELAY POLL ERROR]', err.message);
  }
}

console.log(`Club OS Print Relay running against ${BASE_URL} (poll every ${POLL_MS}ms)`);
setInterval(tick, POLL_MS);
tick();
