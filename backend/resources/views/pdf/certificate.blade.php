<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Certificats de formation</title>
  <style>
    @font-face { font-family: 'Montserrat'; font-style: normal; font-weight: normal; src: url('{{ $assets['fonts'] }}/Montserrat-Regular.ttf') format('truetype'); }
    @font-face { font-family: 'Montserrat'; font-style: normal; font-weight: bold; src: url('{{ $assets['fonts'] }}/Montserrat-Bold.ttf') format('truetype'); }
    @font-face { font-family: 'Montserrat'; font-style: italic; font-weight: normal; src: url('{{ $assets['fonts'] }}/Montserrat-Italic.ttf') format('truetype'); }
    @font-face { font-family: 'MontserratSemi'; font-style: normal; font-weight: normal; src: url('{{ $assets['fonts'] }}/Montserrat-SemiBold.ttf') format('truetype'); }

    @page { size: A4 landscape; margin: 0; }
    html, body { margin: 0; padding: 0; }
    body { font-family: 'Montserrat', 'DejaVu Sans', sans-serif; color: #111111; }

    .page { position: relative; width: 297mm; height: 209.5mm; overflow: hidden; page-break-after: always; }
    .page.last { page-break-after: auto; }
    .bg { position: absolute; top: 0; left: 0; width: 297mm; height: 210mm; }

    .center { position: absolute; left: 30mm; width: 237mm; text-align: center; }
    .logo { position: absolute; top: 9mm; left: 123.5mm; width: 50mm; }
    .rccm { top: 26.5mm; font-size: 7.5pt; letter-spacing: 0.2pt; }
    .title { top: 33mm; font-size: 27pt; font-weight: bold; letter-spacing: 0.5pt; }
    .subtitle { top: 47mm; font-size: 13pt; letter-spacing: 1pt; }
    .awarded { top: 57mm; font-size: 8.5pt; font-style: italic; line-height: 1.35; }
    .name { top: 67mm; font-size: 21pt; font-weight: bold; letter-spacing: 0.4pt; }
    .name-line { position: absolute; top: 79.5mm; left: 88.5mm; width: 120mm; border-bottom: 0.6mm solid #222222; }
    .followed { top: 83mm; font-size: 8.5pt; line-height: 1.35; }
    .course { top: 93mm; font-size: 18pt; font-weight: bold; color: #B3141B; letter-spacing: 0.3pt; }
    .period { top: 105mm; font-size: 10.5pt; font-weight: bold; }
    .mention { top: 111.5mm; font-size: 9pt; }
    .witness { top: 119mm; font-size: 8pt; font-style: italic; line-height: 1.35; }

    .meta { position: absolute; top: 147mm; left: 24mm; width: 70mm; font-size: 7.8pt; line-height: 1.15; }
    .meta .row { margin-bottom: 2.6mm; }
    .meta .label { font-family: 'MontserratSemi', 'Montserrat', sans-serif; }
    .meta .en { font-style: italic; color: #444444; font-size: 7pt; }
    .meta .value { font-weight: bold; }

    .qr { position: absolute; top: 141mm; left: 100mm; width: 34mm; height: 34mm; background: #ffffff; padding: 1.5mm; }
    .qr img { width: 34mm; height: 34mm; }
    .qr-hint { position: absolute; top: 179mm; left: 92mm; width: 52mm; text-align: center; font-size: 5.8pt; color: #333333; }

    .signatory { position: absolute; top: 141mm; left: 168mm; width: 90mm; text-align: center; }
    .signatory .role { font-size: 12pt; font-weight: bold; }
    .stamp { position: absolute; top: 148mm; left: 188mm; width: 40mm; }
    .signature { position: absolute; top: 153mm; left: 196mm; width: 46mm; }
    .signatory-name { position: absolute; top: 186mm; left: 168mm; width: 90mm; text-align: center; font-size: 9pt; font-weight: bold; }

    .revoked { position: absolute; top: 80mm; left: 48mm; width: 200mm; text-align: center; font-size: 60pt; font-weight: bold; color: #DC2626; border: 2mm solid #DC2626; transform: rotate(-18deg); opacity: 0.55; }
  </style>
</head>
<body>
@foreach ($pages as $i => $p)
  <div class="page {{ $loop->last ? 'last' : '' }}">
    <img class="bg" src="{{ $assets['background'] }}" alt="">

    <img class="logo" src="{{ $assets['logo'] }}" alt="Pekegno">
    @if ($p['branding']['rccm'] !== '')
      <div class="center rccm">NUMERO RCCM : {{ $p['branding']['rccm'] }}</div>
    @endif

    <div class="center title">CERTIFICAT DE FORMATION</div>
    <div class="center subtitle">TRAINING CERTIFICATE</div>
    <div class="center awarded">
      Ce document est fièrement décerné pour une réalisation honorable à<br>
      This document is proudly awarded for an honorable achievement to
    </div>

    <div class="center name" style="font-size: {{ $p['name_size'] ?? 21 }}pt;">{{ $p['name'] }}</div>
    <div class="name-line"></div>

    <div class="center followed">
      A suivi avec succès une formation sur<br>
      has successfully completed a training course on
    </div>
    <div class="center course" style="font-size: {{ $p['course_size'] ?? 18 }}pt;">{{ $p['course'] }}</div>
    @if ($p['from'] && $p['to'])
      <div class="center period">Du {{ $p['from'] }} au {{ $p['to'] }}</div>
    @endif
    @if ($p['certificate']->mention)
      <div class="center mention">Mention : <strong>{{ $p['certificate']->mention }}</strong></div>
    @endif
    <div class="center witness">
      En foi de quoi, la présente certification lui est délivrée pour servir et valoir ce que de droit.<br>
      In witness whereof, this certification is issued to the holder to serve and be valid for all legal purposes.
    </div>

    <div class="meta">
      <div class="row">
        <span class="label">Numéro du Certificat :</span> <span class="value">{{ $p['certificate']->number }}</span><br>
        <span class="en">Certificate number</span>
      </div>
      <div class="row">
        <span class="label">Délivré le :</span> <span class="value">{{ $p['issued_on'] }}</span><br>
        <span class="en">Delivered on</span>
      </div>
      <div class="row">
        <span class="label">Valable jusqu'au :</span> <span class="value">{{ $p['expires_on'] }}</span><br>
        <span class="en">Valid until</span>
      </div>
    </div>

    <div class="qr"><img src="{{ $p['qr'] }}" alt="QR"></div>
    <div class="qr-hint">Scannez pour vérifier l'authenticité / Scan to verify</div>

    <div class="signatory"><div class="role">{{ $p['branding']['signatory_title'] }}</div></div>
    @if ($p['branding']['stamp_path'])
      <img class="stamp" src="{{ $p['branding']['stamp_path'] }}" alt="">
    @endif
    @if ($p['branding']['signature_path'])
      <img class="signature" src="{{ $p['branding']['signature_path'] }}" alt="">
    @endif
    @if ($p['branding']['signatory_name'] !== '')
      <div class="signatory-name">{{ mb_strtoupper($p['branding']['signatory_name']) }}</div>
    @endif

    @if ($p['revoked'])
      <div class="revoked">RÉVOQUÉ</div>
    @endif
  </div>
@endforeach
</body>
</html>
