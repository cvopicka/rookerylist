// Passkey helpers: convert between the server's JSON (base64url strings)
// and the ArrayBuffers the browser WebAuthn API needs.

const b64urlToBuf = (s) => {
  const pad = '='.repeat((4 - (s.length % 4)) % 4);
  const bin = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/'));
  return Uint8Array.from(bin, (c) => c.charCodeAt(0)).buffer;
};
const bufToB64url = (buf) => {
  let bin = '';
  for (const b of new Uint8Array(buf)) bin += String.fromCharCode(b);
  return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
};

export const passkeysSupported = () =>
  typeof window.PublicKeyCredential === 'function' && !!navigator.credentials;

function friendlyError(e) {
  if (e?.name === 'NotAllowedError') return new Error('Passkey request was canceled or timed out.');
  if (e?.name === 'InvalidStateError') return new Error('This device already has a passkey for this account.');
  if (e?.name === 'SecurityError') return new Error('Passkeys need a secure (https) connection.');
  return e instanceof Error ? e : new Error(String(e));
}

/** Registration: returns JSON-safe credential for POSTing to the server. */
export async function createPasskey(publicKey) {
  const opts = {
    ...publicKey,
    challenge: b64urlToBuf(publicKey.challenge),
    user: { ...publicKey.user, id: b64urlToBuf(publicKey.user.id) },
    excludeCredentials: (publicKey.excludeCredentials || []).map((c) => ({ ...c, id: b64urlToBuf(c.id) })),
  };
  let cred;
  try { cred = await navigator.credentials.create({ publicKey: opts }); } catch (e) { throw friendlyError(e); }
  return {
    id: cred.id,
    rawId: bufToB64url(cred.rawId),
    type: cred.type,
    response: {
      clientDataJSON: bufToB64url(cred.response.clientDataJSON),
      attestationObject: bufToB64url(cred.response.attestationObject),
    },
  };
}

/** Sign-in: returns JSON-safe assertion for POSTing to the server. */
export async function getPasskey(publicKey) {
  const opts = {
    ...publicKey,
    challenge: b64urlToBuf(publicKey.challenge),
    allowCredentials: (publicKey.allowCredentials || []).map((c) => ({ ...c, id: b64urlToBuf(c.id) })),
  };
  let cred;
  try { cred = await navigator.credentials.get({ publicKey: opts }); } catch (e) { throw friendlyError(e); }
  return {
    id: cred.id,
    rawId: bufToB64url(cred.rawId),
    type: cred.type,
    response: {
      clientDataJSON: bufToB64url(cred.response.clientDataJSON),
      authenticatorData: bufToB64url(cred.response.authenticatorData),
      signature: bufToB64url(cred.response.signature),
      userHandle: cred.response.userHandle ? bufToB64url(cred.response.userHandle) : null,
    },
  };
}
