# Veeam Cloud Backup On-/Offboarding – Übergabe zur Integration in Compass

Stand: 27.11.2026. Dieses Dokument richtet sich an die KI bzw. die Entwickler, die die Funktionen dieses
Prototyps (Symfony-App „backupboarding“) in **Compass** (die zentrale Webapp von layer7) übernehmen.
Es beschreibt, was die App tut, wie die angebundenen Systeme funktionieren, welche Schutzregeln zwingend
sind, welche Eigenheiten der APIs im Live-Test aufgefallen sind, und wie Bestandskunden übernommen werden
können.

> **Wichtigster Grundsatz:** Alle angebundenen Systeme sind **Produktivsysteme**. Es darf nie etwas
> geändert oder gelöscht werden, das nicht nachweislich zu genau diesem Kunden gehört und dafür
> freigegeben ist. Vor jeder neuen Schreibfunktion: erst lesend prüfen, dann mit einem Testkunden live
> testen, alles wieder abbauen und den Bestand vorher/nachher vergleichen.

---

## 1. Fachlicher Zweck

layer7 betreibt „layer7 Managed Backup“ (Veeam Cloud Connect). Jeder Kunde bekommt:

1. eine eigene **Hetzner Storage Box** (Speicher für die Backups, Grösse je nach Buchung),
2. in **Veeam Backup & Replication (VBR, zentral)** ein SMB-Repository auf diese Box samt Zugangsdaten,
3. in der **Veeam Service Provider Console (VSPC)** eine Company (Portal-Login), einen
   Cloud-Connect-Tenant (damit sichert der VBR des Kunden in die Cloud) und eine Backup-Ressource
   (Tenant → Repository, Kontingent = Box-Grösse),
4. in **VCSP Pulse** (Veeam-Lizenzportal, über die VSPC angebunden) einen Kundeneintrag und eine
   **Miet-Lizenz** (Rental) für den VBR beim Kunden.

Beim Offboarding wird alles in umgekehrter Reihenfolge entfernt.

Bisher wurde das von Hand gemacht. Der Prototyp automatisiert es Schritt für Schritt mit
Fortschrittsanzeige, Probe-Modus und strengen Schutzregeln. Alle Schritte sind **live getestet**
(Anlegen und Entfernen, mehrfach, Bestand danach identisch).

---

## 2. Architektur des Prototyps

- Symfony 8.1, PHP 8.5, Twig, Stimulus (AssetMapper), **keine Datenbank**.
- Die Zuordnung Kunde ↔ Objekte steht als **Labels an der Hetzner-Box** (siehe Abschnitt 5).
- Kundendaten sind Platzhalter: `src/Data/Kunden.php` (feste Testkunden). In Compass kommen sie aus den
  echten Stammdaten (Kundennummer, Firma, Land, Kürzel aus Tanss).
- Ablauf: Formular → Zusammenfassung → Fortschrittsseite. Der Browser ruft jeden Schritt einzeln per
  POST auf (`assets/controllers/ablauf_controller.js`). Der Server merkt sich den Fortschritt in der Session
  (ohne Passwörter), damit kein Schritt doppelt läuft und ein fehlgeschlagener Schritt wiederholt werden kann.

### Dateien

| Bereich | Datei | Inhalt |
|---|---|---|
| Ablauf | `src/Service/OnboardingAblauf.php` | Schritte, Reihenfolge, Vorabprüfung, Hetzner-Box anlegen |
| | `src/Service/OffboardingAblauf.php` | Schritte rückwärts, Löschfreigabe per Box-Namen |
| Hetzner | `src/Hetzner/StorageBoxClient.php` | Storage-Box-API (anlegen, umbenennen, Labels, löschen) |
| | `src/Hetzner/PasswortGenerator.php`, `BoxAnsicht.php`, `BoxProtokoll.php` | Passwort, Anzeige, Protokoll (siehe Hinweis 9.6) |
| VBR | `src/Vbr/VbrClient.php` | REST-API, Schutzregeln, Specs für Credential/Repository |
| | `src/Service/VbrEinbindung.php` | Credential + SMB-Repo anlegen (mit Wiederholung), entfernen |
| VSPC | `src/Vspc/VspcClient.php` | **lesender** Zugriff (eigener Lese-Token) |
| | `src/Vspc/VspcSchreiber.php` | **schreibender** Zugriff (Admin-Token), alle Schutzregeln für VSPC und Pulse |
| | `src/Service/VspcEinbindung.php` | Company + Tenant + Backup-Ressource anlegen/entfernen |
| Pulse | `src/Service/PulseEinbindung.php` | Pulse-Company anlegen/übernehmen, Lizenz anlegen/zuweisen/entziehen/löschen |
| Zuordnung | `src/Service/KundenBackup.php` | Hetzner-Labels lesen/schreiben |
| Anzeige | `src/Vspc/Dateneingang.php` | letzter Dateneingang je Box (Tenant-Aktivität) |
| | `src/Vspc/BackupJobs.php` | Status der Backup-Jobs beim Kunden je Box |
| Kürzel | `src/Service/KuerzelGenerator.php` (+ `assets/controllers/kuerzel_controller.js`) | Vorschlag aus Firmenname |
| Lizenzpunkte | `src/Data/VeeamLizenzen.php` | Editionen und Punkte je Workload |
| Prüfbefehle | `src/Command/VbrPruefenCommand.php`, `VspcPruefenCommand.php` | nur lesend, zeigen auch, was gesendet würde |
| Tests | `tests/Vbr/`, `tests/Vspc/`, `tests/Service/` | Schutzregeln gegen simulierte APIs (MockHttpClient) |

Die Klassen `VbrClient`, `VspcClient`, `VspcSchreiber`, `StorageBoxClient` und die `*Einbindung`-Services
sind weitgehend unabhängig von der Oberfläche und können nach Compass übernommen werden (siehe Abschnitt 10).

---

## 3. Konfiguration

Alle Werte über Umgebungsvariablen (`.env` mit Platzhaltern im Repo, echte Werte in `.env.local`,
**nie committen**). In Compass gehören die Geheimnisse in den dortigen Secret-Speicher.

| Variable | Bedeutung |
|---|---|
| `HETZNER_API_URL` | `https://api.hetzner.com/v1/` |
| `HETZNER_API_TOKEN` | Token des Hetzner-Projekts. **Achtung:** der Token des Prototyps gehört zu einem *Testprojekt*; die produktiven Boxen liegen in einem anderen Projekt. |
| `HETZNER_STANDORT` | `fsn1` |
| `HETZNER_PROTOKOLL` | Pfad einer Textdatei für Box-Protokoll (nur Prototyp, siehe 9.6) |
| `VSPC_API_URL` | `https://veeam.l7cloud.io:10443/api/v3/` (nur über VPN erreichbar) |
| `VSPC_API_TOKEN` | API-Key nur lesend |
| `VSPC_API_TOKEN_SCHREIBEN` | API-Key des VSPC-**Admin**-Kontos (Entscheidung des Betreibers; ein Dienstkonto mit Rolle „Portal Operator“ darf die API nicht nutzen, „Portal Administrator“ hätte dieselben Rechte wie Admin) |
| `VSPC_SCHREIBEN` | `0` = Probe (nichts senden), `1` = wirklich schreiben |
| `PULSE_SCHREIBEN` | eigener Schalter für Pulse (kostet Geld); wirkt nur zusammen mit `VSPC_SCHREIBEN=1` |
| `VSPC_WAN_BESCHLEUNIGER` | UID des WAN-Beschleunigers für neue Backup-Ressourcen |
| `VBR_API_URL` | `https://veeam.l7cloud.io:9419/` (VBR 13.0.1 auf demselben Host wie die VSPC) |
| `VBR_API_VERSION` | `1.2-rev0` (Header `x-api-version`) |
| `VBR_USERNAME`, `VBR_PASSWORD` | lokales Dienstkonto auf dem VBR-Server (Rolle „Veeam Backup Administrator“), Format `HOST\benutzer` |
| `VBR_CERT_PIN` | SHA-256 des öffentlichen Schlüssels (SPKI, base64) des VBR-Zertifikats |
| `VBR_SCHREIBEN` | `0` = Probe, `1` = wirklich schreiben |

**Schreibschalter:** Standard ist überall `0`. Mit `0` laufen alle Schritte als „Probe“: sie lesen echte Daten
und zeigen an, was genau gesendet würde, senden aber nichts. Das ist für Compass beizubehalten
(z. B. als Einstellung pro Umgebung plus ausdrückliche Freigabe).

**VBR-Zertifikat:** selbst signiert und ohne passenden Hostnamen. Statt die Prüfung abzuschalten wird der
öffentliche Schlüssel fest hinterlegt (Public-Key-Pinning; Symfony HttpClient `peer_fingerprint: pin-sha256`,
dafür `verify_peer/verify_host: false`). Pin ermitteln:

```
openssl s_client -connect veeam.l7cloud.io:9419 </dev/null 2>/dev/null \
 | openssl x509 -pubkey -noout | openssl pkey -pubin -outform der \
 | openssl dgst -sha256 -binary | base64
```

HTTP-Clients: siehe `config/packages/framework.yaml` (`hetzner.client`, `vspc.client`,
`vspc_schreiben.client`, `vbr.client`).

### 3.1 Zugänge und Tokens

Grundsätze für alle Zugänge:
- **Nie ins Repo:** `.env` enthält nur leere Platzhalter; echte Werte in `.env.local` (git-ignoriert) bzw. im
  Secret-Speicher von Compass. Vor jedem Commit prüfen, dass keine Zugangsdaten mitgehen.
- **Nie ausgeben:** Tokens nicht in Logs, Fehlermeldungen, Konsolenausgaben oder Oberflächen anzeigen
  (auch nicht beim Prüfen der Konfiguration – nur Variablennamen bzw. „gesetzt/nicht gesetzt“ ausgeben).
- **Getrennt nach Zweck:** Lese- und Schreibzugriff wo möglich mit getrennten Zugängen; der Schreibzugang
  wird nur geladen, wenn der jeweilige Schreibschalter an ist.
- **Rotation:** Jeder Zugang muss ohne Code-Änderung austauschbar sein (nur Secret ändern). Nach einem
  Wechsel: lesender Prüfbefehl (Abschnitt 12) und Probe-Lauf. Ein Token, der irgendwo im Klartext
  aufgetaucht ist (Chat, Ticket, Log), sofort widerrufen und neu erstellen.

| Zugang | Wo erstellen | Rechte / Hinweise |
|---|---|---|
| **Hetzner API-Token** (`HETZNER_API_TOKEN`) | Hetzner Console → Projekt → Sicherheit → API-Tokens | Gilt **nur für ein Projekt**. „Lesen & Schreiben“ für An-/Ablegen; für den reinen Bestandsabgleich reicht ein Lese-Token. Prototyp nutzt ein **Testprojekt** – für den Echtbetrieb Token des produktiven Projekts (ggf. je Projekt einen) anlegen. Wird beim Erstellen nur einmal angezeigt. |
| **VSPC API-Key lesend** (`VSPC_API_TOKEN`) | VSPC-Portal, als Benutzer mit Leserechten: Benutzerprofil → API-Keys | Für alle lesenden Abfragen (Vorabprüfung, Dateneingang, Job-Stati, Bestandsabgleich). |
| **VSPC API-Key schreibend** (`VSPC_API_TOKEN_SCHREIBEN`) | VSPC-Portal, angemeldet als **Administrator**: Benutzerprofil → API-Keys | Betreiberentscheidung: Admin-Key. Ein eigener Dienstbenutzer mit Rolle „Portal Operator“ darf die API nicht nutzen; „Portal Administrator“ hätte dieselben Rechte wie der Admin – daher kein Gewinn. Passwort-Anmeldung (`POST /api/v3/token`) vermeiden: dauert ~40 s, bei Fehlversuchen HTTP 429. Der Key gilt auch für Pulse (Pulse läuft über die VSPC). |
| **VBR-Dienstkonto** (`VBR_USERNAME`, `VBR_PASSWORD`) | Auf dem VBR-Server (Windows, nicht in einer Domäne): lokaler Benutzer, dann in der VBR-Konsole unter *Users and Roles* die Rolle **Veeam Backup Administrator** zuweisen | Format `HOSTNAME\benutzer`. Die REST-API (Port 9419) holt damit per OAuth2 (password grant) ein Token; Token wird bis kurz vor Ablauf wiederverwendet. Beim Anlegen des Windows-Benutzers: Beschreibung max. 48 Zeichen. Passwort ohne Ablauf oder mit geregeltem Wechsel. |
| **VBR-Zertifikats-Pin** (`VBR_CERT_PIN`) | Befehl oben | Kein Geheimnis, aber sicherheitsrelevant: ändert sich, wenn das VBR-Zertifikat erneuert wird – dann schlägt jede Verbindung mit „public key does not match pinned public key“ fehl. Pin neu ermitteln und **vorher prüfen**, dass das neue Zertifikat wirklich vom VBR-Server stammt. |
| **VCSP Pulse / ProPartner** | propartner.veeam.com → Pulse | Kein API-Zugang der App nötig; nur für die manuelle Deaktivierung von Pulse-Companies. Die VSPC selbst ist per Pulse-Token angebunden (VSPC → Pulse-Plugin → Plugin Status); dieser Token läuft ab und muss in der VSPC erneuert werden – sonst schlagen alle Pulse-Schritte fehl (`GET pulse` → `status`). |

Prüfen, ob alles gesetzt ist, ohne Werte zu zeigen (Beispiel):

```
grep -oE '^(HETZNER_API_TOKEN|VSPC_API_TOKEN|VSPC_API_TOKEN_SCHREIBEN|VBR_USERNAME|VBR_PASSWORD|VBR_CERT_PIN)=.' .env.local | cut -d= -f1
```

---

## 4. Namens- und Kürzelregeln (layer7-Wiki „Name Standard für Kunden“)

- **Kundenkürzel:** 3–4 Zeichen, A–Z und 0–9. Es ist **in der Kundendoku (Tanss) festgelegt** und wird auch
  für Gerätenamen verwendet (z. B. `BRS-SRV-DC01`, `BRS-FW01`, `BRS-PC01`). In Compass das Kürzel aus den
  Stammdaten nehmen; der Generator (`KuerzelGenerator`) ist nur ein Vorschlag für Neukunden ohne Kürzel
  (ein Wort → erste 4 Buchstaben; mehrere Wörter → Anfangsbuchstaben, max. 4; bei zwei Wörtern auf 3
  aufgefüllt). Zusammengesetzte Wörter („Pflegedienst“ → PD) erkennt er nicht.
- **Storage Box:** `STBX-<KÜRZEL>-<Hetzner-Box-ID>`, z. B. `STBX-PDH-351303`. Die ID vergibt Hetzner erst
  beim Anlegen → Box zuerst als `STBX-<KÜRZEL>` anlegen, dann umbenennen.
- **VBR-Repository:** Name = Box-Name. **VBR-Credential:** Benutzer = Box-Benutzer (`uNNNNNN`).
- **VSPC-Company:** Name = Firmenname. **Login (Company-Owner)** = Kürzel in Kleinbuchstaben.
- **Cloud-Connect-Tenant:** Name = Kürzel in Kleinbuchstaben (gleich wie Login), gleiches Passwort wie der Login.
- **Pulse-Company:** Name = Firmenname (wird aus der VSPC-Company übernommen).
- **Pulse-Lizenz:** Beschreibung `Firma JJJJ-MM-TT hh:mm` (bei App-Objekten mit Markierung davor, s. u.).

**Altbestand weicht ab:** Viele bestehende Boxen haben längere oder andere Kürzel als die Gerätenamen
(z. B. Box `STBX-TORBAU-…`, Kunden-VBR `TORB-SRV-VEEAM`). Von 36 STBX-Repositories haben 19 ein Kürzel
mit mehr als 4 Zeichen. Bestehende Namen **nicht** umbenennen (Kunden-VBRs sichern auf diese Namen).

---

## 5. Wie die App „ihre“ Objekte erkennt (Eigentum und Schutzregeln)

### 5.1 Markierung
Jedes von der App angelegte Objekt trägt am Anfang der Beschreibung/Notizen `[backupboarding]`:

| Objekt | Feld |
|---|---|
| VBR-Credential, VBR-Repository | `description` |
| VSPC-Company | `notes` der Organisation (`GET organizations/{uid}`) |
| Cloud-Connect-Tenant | `description` |
| Pulse-Lizenz | `description` |
| Pulse-Company | hat **kein** Beschreibungsfeld → nur über ID |

Format: `[backupboarding] Kunde <Kundennr> · <Box-Name>` bzw. bei Lizenzen `[backupboarding] <Firma> <Datum>`.

### 5.2 IDs als Hetzner-Labels
An der Box stehen (Hetzner-Labels, Werte max. 63 Zeichen, `A–Z a–z 0–9 - _ .`):

| Label | Inhalt |
|---|---|
| `app` | `backupboarding` (Box wurde von der App angelegt) |
| `kundennr`, `kuerzel`, `edition`, `anzahl_vm`, `anzahl_server`, `anzahl_workstation`, `punkte` | Buchung |
| `vbr_credential`, `vbr_repository` | IDs in VBR |
| `vspc_company`, `vspc_tenant` | UIDs in der VSPC |
| `pulse_tenant` | ID der Pulse-Company (z. B. `a7mTS000000ZgdtYAC`) |
| `pulse_lizenz` | UID der Pulse-Lizenz |

Achtung: `PUT storage_boxes/{id}` mit `labels` **ersetzt alle Labels** → immer erst lesen, zusammenführen,
dann schreiben (`StorageBoxClient::ergaenzeLabels`).

**In Compass** sollten diese Zuordnungen in der Datenbank stehen (siehe Abschnitt 10); die Labels können als
Spiegel erhalten bleiben.

### 5.3 Schutzregeln (zwingend, alle durch Tests abgedeckt)
1. Schreiben nur mit Schalter = 1; sonst Exception, nichts gesendet.
2. Neue Objekte müssen die Markierung tragen, sonst wird nicht angelegt.
3. Gelöscht wird nur, wenn **ID + Name/Login + Markierung** übereinstimmen.
4. VSPC-Company wird nur gelöscht, wenn ihr **kein Tenant** mehr zugeordnet ist.
5. Tenant löschen mit `deleteBackups=false`, Company mit `removeAllAgents=false` (Daten verschwinden mit der
   Box; beim Kunden wird nichts deinstalliert).
6. Pulse: Lizenz nur zuweisen/entziehen/löschen, wenn sie markiert ist und keiner **anderen** Company gehört;
   Pulse-Company/Lizenz nur für eine markierte VSPC-Company.
7. Vor dem Anlegen einer Lizenz werden die **Punkte je Workload** in Pulse mit denen der App verglichen; bei
   Abweichung Abbruch (nie mehr Punkte bestellen als angezeigt).
8. Hetzner-Box löschen nur nach Bestätigung durch Eintippen des Box-Namens, und nur wenn Label `app` und
   `kundennr` passen.
9. Unmittelbar vor dem Anlegen wird erneut auf Namenskonflikte geprüft.
10. Mehrdeutigkeiten → abbrechen statt raten (z. B. mehr als eine Site, mehr als ein Pulse-Vertrag, mehrere
    gleichnamige ungemappte Pulse-Companies, Mount-Server nicht eindeutig).

---

## 6. Abläufe

### 6.1 Onboarding (Reihenfolge ist zwingend)

| # | Schritt | Was passiert |
|---|---|---|
| 1 | `vorabpruefung` | nur lesend: Hetzner (Box mit Präfix `STBX-KÜRZEL`), VBR (Repo/Credential), VSPC (Company-Name, Tenant = Kürzel, Portal-Benutzer = Kürzel), Pulse (gleichnamige **gemappte** Company) |
| 2 | `hetzner` | Box anlegen (nur SMB, extern erreichbar), umbenennen auf `STBX-KÜRZEL-ID`, Labels; **VBR-Credential gleich hier**, weil das Box-Passwort nur in diesem Moment bekannt ist |
| 3 | `cloudconnect` | SMB-Repository in VBR auf `\\<box-server>\backup` |
| 4 | `vspc_company` | Company + Tenant (gleiches, neu erzeugtes Passwort; wird einmal angezeigt, nie gespeichert) |
| 5 | `vspc_tenant` | Backup-Ressource: Box-Repository dem Tenant zuweisen |
| 6 | `pulse` | Sync, Pulse-Company anlegen oder übernehmen, Lizenz anlegen, zuweisen |
| 7 | `zugangsdaten` | Zugangsdaten anzeigen (Box: Server, Benutzer, Passwort, Share; VSPC: Login, Passwort) |

### 6.2 Offboarding
`pulse` (Lizenz entziehen + löschen) → `vspc_tenant` → `vspc_company` → `cloudconnect` (Repo, dann
Credential) → `hetzner` (Box löschen) → `abschluss` (Box bei Hetzner weg?).
Am Ende Bereich **„Noch von Hand zu erledigen“**: Pulse-Company deaktivieren (siehe 7.4).

### 6.3 Einstellungen neuer Objekte (wie bei den bestehenden Kunden, aus dem Bestand ermittelt)

**Hetzner-Box:** `samba_enabled: true`, SSH/WebDAV/ZFS aus, `reachable_externally: true`, Standort `fsn1`,
Typen `BX11` (1 TB), `BX21` (5 TB), `BX31` (10 TB), `BX41` (20 TB).

**VBR-Credential:** `type: Standard`, `username` = Box-Benutzer, Passwort = Box-Passwort.

**VBR-SMB-Repository** (`VbrClient::smbRepositorySpec`): `type: Smb`, `sharePath = \\<server>\backup`,
Gateway automatisch, 4 Tasks, kein Bandbreitenlimit, `perVmBackup: true`, `alignDataBlocks: true`,
Mount-Server = der VBR-Server selbst (einziger `WindowsHost`), IR-Cache `C:\ProgramData\Veeam\Backup\IRCache\`,
vPower NFS an (Ports 1063/2049).

**VSPC-Company** (`POST organizations/companies`):
`organizationInput {name, countryName (englisch), locationAdmin0Code (ISO-2 klein), notes}`,
`ownerCredentials {userName, password}`, `subscriptionPlanUid` = Plan „Default subscription plan“,
`isRestAccessEnabled: false`, `isAlarmDetectEnabled: false`,
`companyServices.remoteServices {isBackupResourcesEnabled: true, backupAgentsManagement {isHardQuotaEnabled: false, workstationAgentsQuota: null, serverAgentsQuota: null}, backupServersManagement {backupServerQuota: null}}`.
Ohne `backupAgentsManagement`/`backupServersManagement` zeigt die VSPC „Backup Resources: Not assigned“.
Keine E-Mail (Willkommensmail wird nur über einen eigenen Endpunkt verschickt – nie aufrufen).

**Cloud-Connect-Tenant** (`POST infrastructure/sites/{siteUid}/tenants`):
`credentials {userName, password}`, `description`, `maxConcurrentTask: 1`,
`gatewaySelectionType: StandaloneGateways`, `gatewayPoolsUids: []`, Failover/Lease/Throttling/Backup-Protection aus,
`assignedForCompany: <companyUid>`.

**Backup-Ressource** (`POST infrastructure/sites/tenants/{tenantUid}/backupResources`):
`repositoryUid` (= VBR-Repository-ID; VSPC-UID und VBR-ID sind identisch), `cloudRepositoryName` = Box-Name,
`storageQuota` = Box-Grösse in Bytes (`storage_box_type.size`), Server/Workstations/VMs unbegrenzt,
`isWanAccelerationEnabled: true`, `wanAcceleratorUid`, `isDefault: true`.

**Pulse-Lizenz** (`POST pulse/licenses`): `productId` nach Edition, `contractId` (der eine Vertrag aus
`GET pulse/contracts`), `description`, `expirationDate`, `isAutomaticReportingEnabled: true`,
`workloads [{workloadId, count}]` (nur Typen mit Anzahl > 0; `workloadId` aus `GET pulse/products`, Name
„VM“/„Server“/„Workstation“). Typ Rental, Einzelkunde.

| Edition (App) | Pulse-Produkt | Punkte VM / Server / Workstation |
|---|---|---|
| VBR Standard | `VBR_STD_11_0_0` | 5 / 11 / 4 |
| VBR Enterprise | `VBR_ENT_11_0_0` | 9 / 11 / 4 |
| VBR Enterprise Plus | `VBR_PLS_11_0_0` | 11 / 11 / 4 |

Die `_11_`-Produkt-IDs vergibt auch das Pulse-Portal bei manuell angelegten Lizenzen (alle 38 Bestandslizenzen);
die Versionsnummer ist intern. Ablaufdatum: wie im Portal vorbelegt **15. des dritten Folgemonats**
(Anlage am 27.11. → 15.02.); Pulse verlängert automatisch gemeldete Lizenzen monatlich selbst.
Kosten entstehen laut Betreiber erst, wenn die Lizenz im VBR des Kunden installiert ist und Backups laufen.

---

## 7. API-Eigenheiten (im Live-Betrieb festgestellt)

### 7.1 Hetzner
- Storage-Box-API unter `api.hetzner.com/v1/storage_boxes` (nicht die alte Robot-API).
- Anlegen/Ändern liefert eine Action → `GET storage_boxes/actions/{id}` bis `success`.
- Eine neue Box ist erst **ein bis zwei Minuten** nach „fertig“ per SMB erreichbar. Das VBR-Repository
  scheitert vorher mit „Cannot connect to share via any of the gateway servers (400)“ → alle 20 s erneut,
  bis 5 Minuten (`VbrEinbindung::legeAnSobaldErreichbar`).

### 7.2 VBR 13 REST
- Anmeldung `POST api/oauth2/token` (password grant), Token cachen.
- Schreibaufträge laufen asynchron: Antwort enthält eine Session → `GET api/v1/sessions/{id}` bis fertig.
- Die REST-API des zentralen VBR liefert **keine** Jobs/Sitzungen der Kunden (nur eigene Wartungsaufgaben).
  Backup-Stati der Kunden kommen aus der VSPC (7.3).

### 7.3 VSPC 9.2, REST v3 (API 3.6.2)
- Listen mit `limit`/`offset`, `meta.pagingInfo.total`.
- Schreibaufträge antworten oft mit **202** + `Location: …/asyncActions/{id}` → pollen bis `succeed`,
  Ergebnis unter `asyncActions/{id}/result`. Header `X-Request-id` (UUID) für Idempotenz mitsenden.
- Tenant löschen dauert ca. **2 Minuten** (asynchron).
- Neue VBR-Repositories kennt die VSPC erst nach ihrem Abgleich (bis ca. 10 Minuten) → vor dem Zuweisen der
  Backup-Ressource auf `GET infrastructure/backupServers/{uid}/repositories` warten.
- Anmeldung per Passwort (`POST /api/v3/token`) dauert ~40 s und führt bei vielen Versuchen zu **HTTP 429**
  → API-Keys verwenden.
- **Backup-Stati der Kunden:** `GET infrastructure/backupServers/jobs` (Jobs aller an die VSPC angebundenen
  Kunden-VBRs; `status` Success/Warning/Failed/Running/None, `lastRun`, `destination` enthält den Box-Namen,
  z. B. `veeam.l7cloud.io\STBX-IMS-642614`). Zustand der Kunden-VBRs über `GET infrastructure/backupServers`
  (`status` Healthy/Inaccessible – bei Inaccessible ist der Job-Status veraltet).
- Letzter Dateneingang: `lastActive` des Tenants, über Backup-Ressource → Repository → Box zugeordnet.

### 7.4 VCSP Pulse (über die VSPC)
- Begriffe: API `pulse/tenants` = in der VSPC „VCSP Pulse Company“ = in Pulse „VCSP Tenant Account“.
- Die VSPC-Einstellung „Company creation in VCSP Pulse“ steht auf **Off** → Pulse-Company muss ausdrücklich
  angelegt werden: `POST pulse/tenants?companyUid=<VSPC-Company>&rewriteExisting=false` (entspricht
  „Create Company → In VCSP Pulse“), legt an **und mappt**.
- Das Pulse-Plugin kennt eine neue VSPC-Company erst nach seinem Abgleich (sonst **404 „Cannot find
  Company“**) → **vor dem Anlegen immer `POST pulse/sync`**, bei 404 alle 15 s erneut (bis 5 Minuten).
- Gibt es schon eine **ungemappte** Pulse-Company mit exakt gleichem Namen (z. B. Kunde kommt zurück), wird
  sie übernommen: `rewriteExisting=true`; danach prüfen, dass genau diese ID gemappt wurde. Eine **gemappte**
  gleichnamige Company ist ein Konflikt.
- Mapping-Status `GET pulse/tenants/{id}` → `mappingStatus` bis `Mapped` warten.
- Lizenz zuweisen: `PATCH pulse/licenses/{uid}` mit `[{"op":"replace","path":"/assignedCompanyUid","value":"<VSPC-Company-UID>"}]`,
  dann `assignStatus` bis `Assigned`. Zuweisen geht nur an gemappte Companies.
- Offboarding: `POST pulse/licenses/{uid}/revoke` → warten bis `NotAssigned` → `DELETE pulse/licenses/{uid}`.
- **Pulse-Companies lassen sich weder über die API noch im VSPC-Plugin löschen** („Remove“ im Plugin entfernt
  nur das Mapping). Wird die VSPC-Company gelöscht, wird die Pulse-Company „NotMapped“. Im Pulse-Portal
  gibt es nur **Deactivate Customer Record**: propartner.veeam.com → „Pulse aufrufen“ → „Bei VCSP Pulse
  anmelden“ → Kunde öffnen → „Deactivate Customer Record“, danach in der VSPC im Pulse-Plugin „Sync Now“.
  Deaktivierte Einträge verschwinden danach aus der VSPC. Das ist ein manueller Schritt; Compass sollte ihn
  als Aufgabe anzeigen und nachhalten.
- Lizenzen, die von Hand in der VSPC angelegt werden, bekommen teils das Vertragsende als Ablaufdatum; über
  die API gesendete Daten wurden unverändert übernommen.

---

## 8. Bestand (Stand 27.11.2026, nur lesend ermittelt)

- VSPC: 60 Companies, 56 Tenants, 39 Backup-Ressourcen; Pulse: 62 Companies, 38 Lizenzen;
  VBR: 42 Repositories (36 davon `STBX-…`), 40 Credentials.
- Kunden-VBRs an der VSPC: 30 (dazu der zentrale), davon gut die Hälfte zeitweise „Inaccessible“.
- Kette Box-Repository → Backup-Ressource → Tenant → Company → Pulse-Mapping → Lizenz, für die 36
  STBX-Repositories:
  - 25 vollständig,
  - 7 ohne Pulse-Lizenz,
  - 3 ohne Tenant (Box/Repository ohne Cloud-Connect-Zuordnung),
  - 1 ohne Pulse-Mapping,
  - 1 Repository mit 2 Tenants.
- Es gibt Tenants ohne Company und Companies ohne Tenant (z. B. Testeinträge) – nicht anfassen.
- Bestehende Tenants haben die Beschreibung „Created by layer7 GmbH with Veeam Service Provider Console at …“.
- Die produktiven Boxen liegen in einem anderen Hetzner-Projekt als der Prototyp-Token → für den Abgleich
  wird ein Token des produktiven Projekts benötigt (ggf. mehrere Projekte).

Ein reproduzierbares Vorgehen für diese Auswertung steht in Abschnitt 11.1.

---

## 9. Hinweise und bekannte Grenzen des Prototyps

1. Fortschritt in der Session: in Compass besser persistent (DB) mit Protokoll, wer wann was ausgelöst hat.
2. Passwörter (Box, VSPC-Login/Tenant) werden nur einmal angezeigt. In Compass direkt in den Passwortspeicher
   (KeePass/Vault) schreiben statt anzeigen.
3. Lange Schritte (bis 10 Minuten Warten auf Abgleich) laufen synchron im Web-Request (`set_time_limit`).
   In Compass als Hintergrundjobs (z. B. Symfony Messenger) mit Statusanzeige umsetzen.
4. Ein Kunde = eine Box. Mehrere Boxen pro Kunde (z. B. Box-Wechsel) sind nicht vorgesehen.
5. Kundendaten sind fest im Code (`src/Data/Kunden.php`); Kundenseite und Kacheln sind teils Platzhalter.
6. `BoxProtokoll` schreibt Box-Zugangsdaten **im Klartext** in eine Textdatei – nur für Testboxen so gewollt,
   in Compass **nicht übernehmen**.
7. Das VSPC-Schreibrecht hängt am Admin-API-Key; dessen Rotation muss in Compass konfigurierbar sein (siehe 3.1).
8. Die Box-Grösse wird nicht nachträglich angepasst (Kontingent der Backup-Ressource = Grösse bei Anlage).
9. Pulse-Lizenz wird nicht nachträglich an geänderte Workload-Anzahlen angepasst (möglich per PATCH der
   Workloads – noch nicht umgesetzt).

---

## 10. Vorschlag: Integration in Compass

### 10.1 Datenmodell (Compass-Datenbank als führende Quelle)

```
Kunde (aus Compass-Stammdaten)
  kundennr, firma, land, kuerzel (aus Tanss, 3–4 Zeichen)

BackupVertrag
  kunde_id, edition, anzahl_vm, anzahl_server, anzahl_workstation, punkte,
  box_typ, status (aktiv | im_onboarding | im_offboarding | beendet), angelegt_am, beendet_am

BackupRessource
  vertrag_id,
  system   (hetzner_box | vbr_credential | vbr_repository | vspc_company | vspc_tenant
            | vspc_backup_resource | pulse_company | pulse_lizenz),
  externe_id, name,
  herkunft (app | uebernommen | manuell),
  angelegt_am, angelegt_von, uebernommen_am, uebernommen_von, entfernt_am

Aufgabe (manuelle Nacharbeit)
  vertrag_id, art (z. B. pulse_company_deaktivieren), text, erledigt_am, erledigt_von

Ablaufprotokoll
  vertrag_id, schritt, zustand, probe (bool), meldung, gesendete_daten (ohne Passwörter), zeitpunkt, benutzer
```

Die Hetzner-Labels bleiben als Spiegel bestehen (die Box „weiss“ dann auch ohne Compass, zu wem sie gehört).

### 10.2 Eigentum in Compass
- `herkunft = app`: angelegt durch App/Compass, trägt die Markierung → Schutzregeln wie heute.
- `herkunft = uebernommen`: Altbestand, ausdrücklich einem Kunden zugeordnet (Abschnitt 11). Kein
  Markierungstext am Objekt; Löschen nur, wenn **ID + Name** zu dem in Compass gespeicherten Datensatz passen,
  mit eigener, deutlich gekennzeichneter Bestätigung und eigenem Schalter.
- Objekte, die in Compass nicht verzeichnet sind, werden **nie** geändert oder gelöscht.

### 10.3 Module
- Die API-Clients mit Schutzregeln (`StorageBoxClient`, `VbrClient`, `VspcClient`, `VspcSchreiber`) und die
  Einbindungen (`VbrEinbindung`, `VspcEinbindung`, `PulseEinbindung`) übernehmen; die Hetzner-Label-Zugriffe
  (`KundenBackup`) durch ein Repository auf `BackupRessource` ersetzen.
- Die Ablaufklassen als Workflow/Statusmaschine mit Hintergrundjobs; die Probe-Logik beibehalten.
- Die Tests (`tests/`) mitnehmen; sie prüfen, dass bei Verstössen **keine** Änderungsanfrage gesendet wird.

### 10.4 Laufender Abgleich (täglicher Job, nur lesend)
Compass ↔ Systeme vergleichen und als Hinweise anzeigen: Ressource fehlt im System, Tenant ohne Ressource,
Lizenz nicht zugewiesen, Kunden-VBR „Inaccessible“, letzter Dateneingang > 24 h (Warnung) / > 72 h (kritisch),
Job-Status Failed/Warning. Werte wie auf der Kundenseite des Prototyps.

---

## 11. Vorgehen für Bestandskunden (Übernahme)

### 11.1 Stufe 1 – Bestandsabgleich (nur lesend)
Für jede Hetzner-Box und jedes `STBX-…`-Repository die Kette ermitteln:

1. Hetzner: alle Boxen (produktives Projekt) → Name `STBX-<KÜRZEL>-<ID>`, Benutzer, Grösse.
2. VBR: `GET api/v1/backupInfrastructure/repositories` → Repository gleichen Namens (prüfen: `share.sharePath`
   zeigt auf den Box-Server), `share.credentialsId` → `GET api/v1/credentials/{id}` (Benutzer = Box-Benutzer).
3. VSPC: `GET infrastructure/sites/tenants/backupResources` → Ressource mit `repositoryUid` = VBR-Repository-ID →
   `tenantUid` → `GET infrastructure/sites/tenants` → `assignedForCompany` → `GET organizations/companies`.
4. Pulse: `GET pulse/tenants` → `mappedMasterOrganizationUid` = Company-UID; `GET pulse/licenses` →
   `assignedCompanyUid` = Company-UID (kann mehrere Lizenzen geben; Edition/Workloads daraus ableiten).
5. Backup-Stati: `GET infrastructure/backupServers/jobs` (über `destination` → Box-Name).

Ergebnis als Tabelle mit Ampel und Auffälligkeiten (fehlende Glieder, mehrere Tenants, Kürzel ≠ Tanss-Kürzel,
Box ohne Repository, Repository ohne Box). Keine Änderungen.

### 11.2 Stufe 2 – Übernahme pro Kunde (mit Bestätigung)
- Benutzer wählt den Compass-Kunden (Kundennummer) zur gefundenen Kette und bestätigt jedes Glied.
- Compass legt `BackupVertrag` + `BackupRessource` (`herkunft = uebernommen`) an und schreibt die
  Hetzner-Labels (Merge!). An VBR/VSPC/Pulse wird **nichts** geändert (Empfehlung; eine sichtbare Markierung
  wie `[backupboarding:übernommen]` wäre möglich, ändert aber den Bestand – Entscheidung offen).
- Edition/Workloads aus der Pulse-Lizenz übernehmen (Produkt → Edition, Workloads → Anzahlen); fehlt die
  Lizenz, als Auffälligkeit melden.

### 11.3 Stufe 3 – Offboarding für übernommene Kunden
Gleicher Ablauf wie 6.2, Schutzprüfung über Compass-Datensatz (ID + Name), zusätzlicher Schalter, Bestätigung
mit Hinweis „nicht von Compass angelegt“. Weiterhin `deleteBackups=false`, `removeAllAgents=false`.

### 11.4 Stufe 4 – Ablösung des Prototyps
Onboarding/Offboarding nur noch in Compass; Prototyp abschalten.

---

## 12. Testvorgehen (bewährt)

1. Neue Funktion zuerst nur lesend gegen die echten Systeme ausprobieren (Prüfbefehle, Probe-Modus).
2. Unit-Tests mit `MockHttpClient`: bei jeder verletzten Regel darf **keine** POST/PUT/PATCH/DELETE-Anfrage
   entstehen (siehe `tests/Vspc/VspcSchreiberSchutzTest.php`, `PulseSchutzTest.php`, `tests/Vbr/VbrClientSchutzTest.php`).
3. Bestand vorher zählen (VSPC Companies/Tenants/Backup-Ressourcen, Pulse Companies/Lizenzen, VBR
   Repositories/Credentials, Hetzner-Boxen).
4. Live-Test mit einem eigenen Testkunden (eindeutiger Name, kleine Workload-Anzahl): Onboarding, prüfen,
   Offboarding, prüfen; Pulse-Company danach deaktivieren.
5. Bestand nachher vergleichen; Schalter wieder auf 0.

Nützliche Befehle im Prototyp:

```
php bin/console app:vbr:pruefen                       # VBR-Repos und Credentials (lesend)
php bin/console app:vbr:pruefen --probe=KÜRZEL        # Konflikte + was angelegt würde
php bin/console app:vspc:pruefen KÜRZEL "Firma" [--edition="VBR Standard" --vm=2 --server=1 --workstation=0]
                                                      # VSPC/Pulse-Konflikte, Schreibstatus, Lizenz-Vorschau
php bin/phpunit                                       # Schutztests
```

---

## 13. Offene Punkte / Entscheidungen

1. Hetzner-Token des **produktiven** Projekts (bzw. aller Projekte mit STBX-Boxen).
2. Technik von Compass (Framework, DB, Jobs) → bestimmt, ob die Module 1:1 übernommen werden.
3. Quelle für Kundenkürzel und Kundennummer (Tanss-Anbindung?).
4. Sollen übernommene Objekte in VSPC/VBR sichtbar markiert werden? (Empfehlung: nein.)
5. Ablage der Passwörter (Vault/KeePass) statt Anzeige.
6. Nachträgliche Änderungen (Box-Grösse, Workloads/Lizenz) – noch nicht umgesetzt.
7. Wer erledigt und quittiert die manuelle Aufgabe „Pulse-Company deaktivieren“?
