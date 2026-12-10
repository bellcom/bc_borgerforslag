# Integrationer — teknisk beslutningsnotat

## Verificerede upstream-referencer

- https://github.com/bellcom/valgsted (composer.json og composer.lock, main).
- https://github.com/OS2web/os2web_nemlogin commit 7e3c4ac223736cec3477ae5e84f036a685257ebd (1.3.0). Drupal 11 deklareret. `os2web_nemlogin.auth_provider`, `getActivePlugin()`, `isAuthenticatedPerson()`, `isAuthenticatedCompany()`, `fetchValue()`, `getSessionInitialized()`, `os2web_nemlogin.login`.
- https://github.com/OS2web/os2web_datalookup commit 843c41b7d77aac8f67995dea9747d33811439765 (3.5.0). `plugin.manager.os2web_datalookup`, `createDefaultInstanceByGroup('cpr_lookup'/'cvr_lookup')`. `ServiceplatformenCPRExtended::lookup($cpr, FALSE, FALSE)` undgår opslag af børn og test-CPR-erstatning; `CprLookupResult` giver fødselsdato, kommune, navn, beskyttelsesflag. `CompanyLookupResult` giver CVR, navn, kommunekode.
- https://github.com/OS2web/os2web_key (1.0.0-rc7 i Valgsted) og https://github.com/OS2web/os2web_audit (1.3.1).
- https://github.com/OS2Forms/os2forms (Valgsted lock: e4430d2fe1bd1773fdb4f3d1f13bb080489c52bf). Develop-branchen indeholder `modules/os2forms_digital_post`. Det afhænger af OS2Forms, webform, webform_submission_log, Advanced Queue, beskedfordeler, datalookup, key, audit. DigitalPostHelper/MeMoHelper er tæt koblet til Webform. Ingen falsk eller hjemmelavet Digital Post-adapter.

Pakker installeres via Composer fra de publicerede upstream-pakker, ikke kopier. Private kunderepos er ikke kopieret. De viste versionskrav er intervaller; kontrollér ny lock mod de verificerede API'er. Valgsted har yderligere Composer-plugins; kun nødvendige, kendte plugins er tilladt i grundprojektet. Hvis en dependency kræver yderligere plugins eller patches, gennemgå dem før aktivering. Ingen global lenient eller disabled security blocking. Ved OS2Forms-sporet kan versionskonflikter, særligt gamle Symfony-constraints og Drupal Webform-moduler, kræve en nyere Bellcom-/OS2Forms-branch. `scripts/add-os2forms.sh` er et eksplicit separat dry-run spor, ikke en bekræftet installation. Det ændrer composer.json lokalt; kør i ny branch.

## Konfiguration af NemLog-in og registeropslag

1. På et tomt testsite uden fixtures: `bash scripts/enable-integrations.sh`.
2. Konfigurér `/admin/config/system/os2web-nemlogin` med godkendt Bellcom-provider. Den inspicerede `bellcom_os2nemlogin`-provider understøtter både CPR og CVR; `fetch_once` skal være FALSE for dette flertrinsflow. Undersøg faktisk sessionoprettelse, tokenvalidering, binding, logout, sessionrotation, LoA, issuer/audience og levetid. POC-adapteren kræver en initialiseret session på højst 900 sekunder. En Drupal-konto alene giver ikke live-adgang. Kontrollér også eID-gateway og virksomhedens repræsentationsrettighed. CVR-opslag beviser ikke repræsentationsret; live CVR skal forblive slået fra, indtil providerens organisationskontekst er godkendt.
3. Konfigurér datalookup (SF1520 extended CPR og korrekt CVR-plugin), certifikater/serviceaftaler via os2web_key. Kontrollér dataminimering og at upstream-modulers egne logs ikke indeholder fortrolige personoplysninger. Kontrollér at test-CPR-erstatning og test-endpoints ikke er aktiveret i live.
4. Gennemgå og test adapteren `src/Identity/Os2Identity.php`. Den afviser ved ukendt identitet, manglende registerdata, registerfejl, uverificeret virksomhedskontekst og udløbet session. Kommunekode normaliseres til fire cifre. Navnebeskyttet privatperson får alias. Virksomheder er aldrig stemmeberettigede, heller ikke ved både CPR- og CVR-kontekst.
5. Først efter godkendt integrationstest på en ny installation uden demo kan en ansvarlig administrator beslutte at sætte de to deployment settings i `settings.local.php` (live er **ikke** produktionsgodkendt af POC):

```php
$settings['bc_borgerforslag_live_enabled'] = TRUE;
// Kun efter validering af organisationskontekst/repræsentationsret:
$settings['bc_borgerforslag_company_context_verified'] = TRUE;
```

POC har ingen dedikeret secret-key-rotation, separat signerede revisionslogs eller krypteret kontaktlager. Brug stabil, stærk Drupal hash_salt; planlæg separat nøgle i Key/Vault og rotationsstrategi før produktion. POC gemmer ikke rå CPR/CVR i egne tabeller; organisationens HMAC bruges til egne forslag. Afklar behov for CVR, Digital Post, repræsentantidentitet, opbevaring og sletning før lagring. Kontaktmail er selvangivet og skal ikke anvendes til følsomme oplysninger. Navn og forslag er offentlige efter godkendelse; administrator skal kontrollere persondata i frit tekstfelt. Afklar lovligt behandlingsgrundlag og arkivering.

## Digital Post og andre integrationer

Kør `scripts/add-os2forms.sh` i en separat branch, hvis kunden skal have Digital Post. Efter dry-run og bekræftet kompatibilitet: installér godkendt OS2Forms-version, gennemgå de eksisterende Webform-handlers og adaptere i Bellcoms aktuelle miljø, og integrér med en kø til officielle meddelelser. Kræver modtageridentitet opbevaret/indhentet sikkert under korrekt hjemmel og serviceaftale. Ingen automatisk Digital Post-afsendelse med POC. ESDH skal følge samme model. Vedligehold integrationsadaptere adskilt fra borgerforslagslogikken. Brug samme core-modul på standalone og integrerede Drupal-sites.

## 0.6 – integrationsoversigt og yderligere spærring

Kontrolleret mod NemLog-in 1.3.1 og Datalookup 3.6.0; Valgsted og OS2Forms anvender de samme modulfamilier. Kundeadministratorens oversigt er /admin/config/content/bc-borgerforslag/integrationer. Den viser lokal konfiguration, ikke sundhedstjek. Konfigurér upstream-moduler som teknisk administrator. Undlad at indtaste rigtige CPR-numre i upstream-testformularer, der viser registerresponsen. Brug kun godkendte testidentiteter på et separat testsite.

Live-adapteren kræver desuden `$settings['bc_borgerforslag_provider_flow_verified'] = TRUE;` efter særskilt accepttest af providerens callback, sessionskift, logout, tokenbinding, repræsentationskontekst og logning. Den inspicerede provider 1.3.1 kan bevare gamle claims ved ny loginrespons, hvilket skal løses/verificeres inden aktivering. Ingen automatisk Drupal-kontooprettelse endnu: NemLog-in-sessionen må ikke give lokale rettigheder uden særskilt sikker identitetsbinding. CVR-kontrollen bruger faktisk returneret LegalUnitIdentifier. Rå CPR/CVR må ikke gemmes i BC-tabeller. CPR-testtilstand og fast test-CPR afvises af live-adapteren. De eksisterende demodata kan ikke anvendes til live-integrationstest.

## 0.6 – isoleret loginflow og automatisk brugeroprettelse

BC bruger den eksisterende Bellcom REST-gateways kontrakt og OS2webs konfiguration og registerplugins, men en separat callback frem for upstream-controllerens delte session. Callback modtager kun token/mnemo efter en engangsstate i samme session. Der oprettes en særskilt Drupal-konto med tilfældigt brugernavn og password, ingen e-mail og ingen administrative roller. CPR/CVR bruges transient; en HMAC gemmes i identitetsbindingen. Der gemmes en kort (15 min.) registerverificeret deltagelsessession, ikke rå CPR/CVR. Deltagelsesregler kontrolleres ved hver handling. Nyt login kræves efter udløb; registeropslag gentages ved nyt login, ikke hver stemme. Ingen e-mailbaseret sammenkædning. Hash salt må ikke ændres uden planlagt migration. Det nye pseudonyme subject-format forudsætter ingen eksisterende live-stemmer. 

Fortsat spærret indtil gatewayens tokenbinding, replaybeskyttelse, session/callback, gateway-logout, privat/erhvervskontekst, registeraftaler, dataminimering og logning er verificeret på separat testinstallation. Callbackens URL kan indeholde et token; konfigurer server/proxy-logning så tokens ikke registreres, før flowet aktiveres. Gatewayens støtte for state i forward-URL og GET-callback skal bekræftes. Brug aldrig demodatabasen til dette. 

Der foretages ingen ændringer eller patches i eksterne moduler. Callbacken er en BC-specifik adapter til den eksisterende gateway, ikke en ny MitID-/SAML-provider. Callback-state forbruges én gang i en lokal expirable key/value-store. Redirects er no-store/no-referrer, men dette erstatter ikke konfiguration af adgangslogs. Konti er uden særlige roller. Ved udløb skal borgeren logge ud og ind igen. Ingen eksisterende lokale medarbejderkonti kobles automatisk.


## Integrationstest på den eksisterende demo (erstatter anbefalingen om separat testsite)

Installationsscriptet aktiverer OS2web NemLog-in, Datalookup, Key og Audit uden at ændre deres kildekode. Teknisk administrator konfigurerer upstream-modulerne som normalt. Brug Bellcoms godkendte testgateway/mnemo og serviceaftaler, ikke produktionsoplysninger. Vælg testtilstand i Serviceplatformens CPR/CVR-plugins og sæt standardplugins til henholdsvis serviceplatformen_cpr_extended og serviceplatformen_cvr. Deaktivér fast test-CPR-erstatning. Behold demo_mode = true. Live skal være slået fra.

I en lokal settings.php/settings.local.php (ikke Git) skal teknisk administrator godkende præcist følgende konfiguration. Erstat alle tomme værdier med godkendte værdier; tomme værdier giver ingen adgang. CPR/CVR skal være strenge uden bindestreger; kun godkendte syntetiske testidentiteter må angives. Undlad at lægge produktions-CPR i listen. Registeropslag foretages kun efter en tilladt identitet og kun med konfigureret testendpoint. Kun ét register behøver at være klargjort for at teste denne identitetstype.

    $settings['bc_borgerforslag_live_enabled'] = FALSE;
    $settings['bc_borgerforslag_integration_test'] = [
      'enabled' => TRUE,
      'gateway' => '',
      'mnemo' => '',
      'cpr_lookup_endpoint' => '',
      'cvr_lookup_endpoint' => '',
      'cpr_ids' => [],
      'cvr_ids' => [],
    ];

Testidentiteter får særskilte HMAC-nøgler og generiske offentlige navne. Testforslag/støtter gemmes i demodatabasen, og eksisterende demomailregler gælder. Den oprindelige demo-loginmulighed bevares. En konto kan ikke genbruges på tværs af test og live. Slå test fra ved at sætte enabled til FALSE og rydde cache. Produktionsbrug af denne demodatabase er fortsat spærret.

Før første login skal teknisk administrator kontrollere, at gateway og aftaler tillader denne callback og at ingen tokens registreres i adgangslogs. Upstream ServiceplatformenBase::query logger CPR/CVR til os2web_audit, og derfor må kun syntetiske testidentiteter benyttes her. Ingen upstream-patch; separat produktionsvurdering af auditlog og databehandling kræves. Koden foretager ikke et eksternt sundhedstjek på integrationsoversigten.

## SOAP og REST

Den aktive OS2web-provider `idp` (SOAP) eller `bellcom_os2nemlogin` (REST) anvendes automatisk. Ingen ændring af upstream-konfiguration eller fetch-once-indstilling. BC bruger den samme gateway-kontrakt som upstream, men eget afgrænset callbackflow; SOAP kalder LogIn på /service/loginservice.wsdl og REST /service/LoginService.php. Begge skal gennem en konkret integrationstest med godkendt testgateway, callback, tokenbinding og testidentiteter. Produktionsspærring og eksisterende CPR/CVR-testkrav bevares. Brug ikke upstream-testformularens visning af rå persondata.

## Opdateret loginmodel i udviklingsmiljø

I demo anvendes den aktive, konfigurerede OS2web NemLog-in-provider uden særskilt login-aktivering eller liste af testbrugere. Samme login bruges til privatpersoner og virksomheder. Kun en vellykket callback opretter en rollefri, pseudonymiseret demokonto. Ingen deltagelse før registerverifikation. Serverindstillingerne for godkendte register-testidentiteter og testendpoints gælder fortsat for CPR/CVR-opslag; produktionsspærringen bevares. Denne model erstatter tidligere krav om separat aktivering af MitID-testlogin. Brug kun en gateway, der er godkendt til udviklingsinstallationen, og beskyt adgangslogs mod login-tokens.
