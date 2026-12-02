interface Issuer {
  stamp_url?: string | null;
  signature_url?: string | null;
  signatory?: string;
}

/**
 * P10 : bloc signature d'une facture / d'un reçu. Le cachet et la signature
 * (PNG sans fond) se superposent, comme sur un document signé à la main ;
 * l'entité signataire (département, agence, direction ou groupe) est écrite dessous.
 */
export function DocumentSignature({ issuer }: { issuer?: Issuer | null }) {
  const signatory = issuer?.signatory || 'La Direction';

  if (!issuer?.stamp_url && !issuer?.signature_url) {
    return <p className="mr-16 font-semibold underline">{signatory}</p>;
  }

  return (
    <div className="flex w-64 flex-col items-center">
      <p className="mb-1 font-semibold underline">{signatory}</p>
      <div className="relative h-40 w-64">
        {issuer.stamp_url && (
          <img src={issuer.stamp_url} alt="Cachet" className="absolute left-1/2 top-0 h-40 w-auto -translate-x-1/2 object-contain opacity-90" />
        )}
        {issuer.signature_url && (
          <img src={issuer.signature_url} alt="Signature" className="absolute left-1/2 top-1/2 h-24 w-auto -translate-x-1/3 -translate-y-1/2 object-contain" />
        )}
      </div>
    </div>
  );
}
