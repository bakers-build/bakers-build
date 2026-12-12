import { hostname } from 'node:os';
import type { AuthContext, DropSHPlugin } from 'dropsh/plugin';
import { type MachineContext, readMachineContext } from './machine-context.js';

/**
 * The label as the device request may carry it: control characters stripped,
 * trimmed, at most 255 characters; nothing left means no label.
 */
export function cleanMachineLabel(raw: unknown): string | undefined {
  if (typeof raw !== 'string') return undefined;
  const label = [...raw.replace(/\p{Cc}/gu, '').trim()]
    .slice(0, 255)
    .join('')
    .trim();
  return label || undefined;
}

/** This machine's label, else its short hostname; never fails a sign-in. */
export async function machineLabel(
  read: () => Promise<Partial<MachineContext>> = () => readMachineContext(),
): Promise<string | undefined> {
  const context = await read().catch(() => ({}) as Partial<MachineContext>);
  return (
    cleanMachineLabel(context.label) ??
    cleanMachineLabel(hostname().split('.')[0])
  );
}

/**
 * Names the asking machine on the device consent page.
 *
 * `@dropsh/plugin-oauth2` sends only `client_id` and `scope` with its device
 * authorization request and has no option for more, so a device-code profile's
 * login gets `machine_label` appended to that one POST's form body.
 */
export function labelDeviceLogin(
  descriptor: Record<string, unknown>,
  plugin: unknown,
  label: () => Promise<string | undefined> = machineLabel,
): unknown {
  const options = (descriptor.with ?? descriptor.options) as
    | Record<string, unknown>
    | undefined;
  const url = options?.device_authorization_url;
  const provider = (plugin as DropSHPlugin | undefined)?.authProvider;
  if (
    descriptor.plugin !== '@dropsh/plugin-oauth2' ||
    options?.type !== 'oauth2_device_code' ||
    typeof url !== 'string' ||
    !provider
  )
    return plugin;
  return {
    ...(plugin as DropSHPlugin),
    authProvider: {
      ...provider,
      async login(ctx: AuthContext) {
        const value = await label();
        if (!value) return provider.login(ctx);
        const http = ctx.http;
        return provider.login({
          ...ctx,
          http: {
            send: (req) =>
              http.send(
                req.method === 'POST' &&
                  req.url === url &&
                  typeof req.body === 'string'
                  ? {
                      ...req,
                      body: `${req.body}&${new URLSearchParams({ machine_label: value })}`,
                    }
                  : req,
              ),
          },
        });
      },
    },
  };
}
