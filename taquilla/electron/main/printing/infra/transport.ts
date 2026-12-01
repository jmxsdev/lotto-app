// Spooler adapter. En Linux/macOS se usa electron-pos-printer (lp -o raw).
// En Windows se usa WritePrinter con datatype RAW vía PowerShell: el
// PrintQueue.AddJob() anterior dependía del datatype por defecto del driver y
// descartaba los bytes ESC/POS en colas EMF/XPS (la app reportaba éxito sin
// imprimir). WritePrinter fuerza RAW y no depende del driver.
import { spawn, type ChildProcess } from 'node:child_process';
import * as fs from 'node:fs';
import * as os from 'node:os';
import * as path from 'node:path';
import type { PosPrinterLike, SendRawOptions, PrintError, PrintErrorCode } from '../types';

const DEFAULT_TIMEOUT_MS = 15000;
const RETRY_REASON = 'Verifique la impresora y la cola antes de reimprimir; no se reintento automaticamente.';

function fail(code: PrintErrorCode, message: string, details?: unknown): PrintError {
  const error = new Error(message) as PrintError;
  error.code = code;
  error.details = details;
  return error;
}
/**
 * Lazy loader: the package may be absent in a pure test worktree.
 */
function loadPosPrinter(): PosPrinterLike {
  const mod = require('electron-pos-printer');
  return (mod && (mod.PosPrinter || (mod.default && mod.default.PosPrinter))) || mod;
}
/**
 * Accepts the module/class directly or a zero-arg loader returning it.
 */
function resolvePrinter(posPrinter: PosPrinterLike | (() => PosPrinterLike)): PosPrinterLike {
  let printer: any = posPrinter;
  try {
    if (typeof printer === 'function' && typeof printer.sendRawCommand !== 'function') printer = printer();
  } catch (error) {
    throw fail('E_TRANSPORT_UNAVAILABLE', 'No se pudo cargar electron-pos-printer.', { cause: error && error.message });
  }
  if (!printer || typeof printer.sendRawCommand !== 'function') {
    throw fail('E_TRANSPORT_UNAVAILABLE', 'electron-pos-printer no esta disponible o no expone sendRawCommand.');
  }
  return printer;
}
function runWithTimeout(printerName: string, invoke: () => Promise<void>, timeoutMs: number): Promise<void> {
  const reason = 'Verifique la impresora y la cola antes de reimprimir; no se reintento automaticamente.';
  return new Promise((resolve, reject) => {
    let settled = false;
    const timer = setTimeout(() => {
      if (settled) return;
      settled = true;
      reject(fail('E_TRANSPORT_TIMEOUT', `No se pudo enviar el documento a "${printerName}": tiempo de espera agotado. ${reason}`));
    }, timeoutMs);
    Promise.resolve().then(invoke).then(
      () => { if (settled) return; settled = true; clearTimeout(timer); resolve(); },
      (error) => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        reject(fail('E_TRANSPORT_FAILED', `No se pudo enviar el documento a "${printerName}": ${error && error.message}. ${reason}`, { cause: error && error.message }));
      },
    );
  });
}

/** Escapa un literal de PowerShell entre comillas simples. */
function escapePowerShellSingle(value: string): string {
  return value.replace(/'/g, "''");
}

/**
 * Script de PowerShell que compila el helper Win32 y envía el archivo con
 * StartDocPrinter(datatype RAW) + WritePrinter. Se escribe a un .ps1 temporal
 * (con BOM UTF-8) y se ejecuta con -File para no pelear con el quoting de -Command.
 */
function buildWindowsRawScript(printerName: string, payloadPath: string): string {
  const printer = escapePowerShellSingle(printerName);
  const payload = escapePowerShellSingle(payloadPath);
  return `$ErrorActionPreference = 'Stop'
Add-Type -TypeDefinition @'
using System;
using System.IO;
using System.Runtime.InteropServices;

public class LottoRawPrinter
{
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    public struct DOCINFOW
    {
        [MarshalAs(UnmanagedType.LPWStr)] public string pDocName;
        [MarshalAs(UnmanagedType.LPWStr)] public string pOutputFile;
        [MarshalAs(UnmanagedType.LPWStr)] public string pDatatype;
    }

    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    public static extern bool OpenPrinter(string pPrinterName, out IntPtr phPrinter, IntPtr pDefault);

    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool ClosePrinter(IntPtr hPrinter);

    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)]
    public static extern int StartDocPrinter(IntPtr hPrinter, int Level, ref DOCINFOW pDocInfo);

    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool EndDocPrinter(IntPtr hPrinter);

    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool StartPagePrinter(IntPtr hPrinter);

    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool EndPagePrinter(IntPtr hPrinter);

    [DllImport("winspool.drv", SetLastError = true)]
    public static extern bool WritePrinter(IntPtr hPrinter, byte[] pBytes, int dwCount, out int dwWritten);

    public static void Send(string printerName, string docName, byte[] bytes)
    {
        IntPtr h;
        if (!OpenPrinter(printerName, out h, IntPtr.Zero))
            throw new Exception("OpenPrinter: " + Marshal.GetLastWin32Error());
        try
        {
            DOCINFOW di = new DOCINFOW();
            di.pDocName = docName;
            di.pDatatype = "RAW";
            if (StartDocPrinter(h, 1, ref di) == 0)
                throw new Exception("StartDocPrinter: " + Marshal.GetLastWin32Error());
            try
            {
                if (!StartPagePrinter(h))
                    throw new Exception("StartPagePrinter: " + Marshal.GetLastWin32Error());
                int written;
                if (!WritePrinter(h, bytes, bytes.Length, out written))
                    throw new Exception("WritePrinter: " + Marshal.GetLastWin32Error());
                EndPagePrinter(h);
            }
            finally { EndDocPrinter(h); }
        }
        finally { ClosePrinter(h); }
    }

    public static void SendFile(string printerName, string docName, string filePath)
    {
        Send(printerName, docName, File.ReadAllBytes(filePath));
    }
}
'@
[LottoRawPrinter]::SendFile('${printer}', 'lotto_ticket', '${payload}')
`;
}

function sendRawWindows(printerName: string, buffer: Buffer, timeoutMs: number): Promise<void> {
  return new Promise((resolve, reject) => {
    let settled = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let child: ChildProcess | undefined;
    const token = `${process.pid}_${Date.now()}_${Math.random().toString(16).slice(2)}`;
    const payloadPath = path.join(os.tmpdir(), `lotto_raw_${token}.bin`);
    const scriptPath = path.join(os.tmpdir(), `lotto_raw_${token}.ps1`);

    const cleanup = () => {
      for (const file of [payloadPath, scriptPath]) {
        try {
          fs.unlinkSync(file);
        } catch {
          // archivo ya borrado o bloqueado por PowerShell; no bloquea el resultado
        }
      }
    };
    const finish = (action: () => void) => {
      if (settled) return;
      settled = true;
      if (timer) clearTimeout(timer);
      cleanup();
      action();
    };

    try {
      fs.writeFileSync(payloadPath, buffer);
      // BOM UTF-8: Windows PowerShell 5.1 lo necesita para leer nombres/paths no ASCII.
      fs.writeFileSync(scriptPath, `\uFEFF${buildWindowsRawScript(printerName, payloadPath)}`, 'utf8');
    } catch (error) {
      cleanup();
      reject(fail('E_TRANSPORT_FAILED', `No se pudo preparar el documento para "${printerName}": ${error instanceof Error ? error.message : 'error de archivo'}. ${RETRY_REASON}`));
      return;
    }

    try {
      child = spawn('powershell.exe', ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', scriptPath], {
        windowsHide: true,
      });
    } catch (error) {
      cleanup();
      reject(fail('E_TRANSPORT_FAILED', `No se pudo iniciar PowerShell para "${printerName}": ${error instanceof Error ? error.message : 'error al lanzar el proceso'}. ${RETRY_REASON}`));
      return;
    }

    let stderr = '';
    timer = setTimeout(() => {
      try {
        child?.kill();
      } catch {
        // el proceso ya termino
      }
      finish(() => reject(fail('E_TRANSPORT_TIMEOUT', `No se pudo enviar el documento a "${printerName}": tiempo de espera agotado. ${RETRY_REASON}`)));
    }, timeoutMs);

    child.stderr?.on('data', (chunk: Buffer) => {
      stderr += chunk.toString();
    });
    child.on('error', (error) => {
      finish(() => reject(fail('E_TRANSPORT_FAILED', `No se pudo ejecutar PowerShell para "${printerName}": ${error.message}. ${RETRY_REASON}`, { cause: error.message })));
    });
    child.on('close', (code) => {
      if (code === 0) {
        finish(resolve);
        return;
      }
      const detail = stderr.trim() || `powershell exit ${code}`;
      finish(() => reject(fail('E_TRANSPORT_FAILED', `No se pudo enviar el documento a "${printerName}": ${detail}. ${RETRY_REASON}`, { cause: detail })));
    });
  });
}

async function sendRaw(printerName: string, buffer: Buffer, { timeoutMs = DEFAULT_TIMEOUT_MS, posPrinter }: SendRawOptions = {}): Promise<void> {
  if (typeof printerName !== 'string' || printerName.trim() === '' || !Buffer.isBuffer(buffer)) {
    throw fail('E_TRANSPORT_INVALID', 'Parametros de transporte invalidos: nombre de impresora y Buffer son obligatorios.');
  }

  // Windows: WritePrinter RAW. La inyeccion de posPrinter se conserva para tests.
  if (process.platform === 'win32' && posPrinter === undefined) {
    return sendRawWindows(printerName, buffer, timeoutMs);
  }

  let printer: PosPrinterLike;
  if (posPrinter !== undefined) {
    printer = resolvePrinter(posPrinter);
  } else {
    let loaded: PosPrinterLike;
    try {
      loaded = loadPosPrinter();
    } catch (error) {
      throw fail('E_TRANSPORT_UNAVAILABLE', 'No se pudo cargar electron-pos-printer.', { cause: error && error.message });
    }
    printer = resolvePrinter(loaded);
  }
  return runWithTimeout(printerName, () => printer.sendRawCommand(printerName, buffer), timeoutMs);
}
export { DEFAULT_TIMEOUT_MS, sendRaw, buildWindowsRawScript };
