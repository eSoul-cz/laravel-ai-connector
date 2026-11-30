# Jak si připojit Claude nebo ChatGPT k aplikaci

S připojeným AI asistentem můžete pracovat s obsahem aplikace běžnou řečí, například:

- „Které stránky jsem v poslední době měnil(a)?“
- „Najdi a shrň, co v aplikaci máme k tématu X.“
- „Navrhni jiný text úvodu této stránky.“

Asistent **jen navrhuje**. Cokoli, co změní existující obsah, se nejprve uloží jako návrh, který v administraci potvrdí člověk. Nový obsah vzniká jako koncept. Zveřejnění webu zůstává vždy vaším krokem v administraci: asistent ho spustit nemůže.

## Co budete potřebovat

- svůj účet do administrace aplikace. Asistenta smí připojit jen uživatel, který má přístup do administrace (tak je to ve výchozím nastavení; rozšíření oprávnění je rozhodnutí projektu),
- adresu konektoru. Najdete ji na stránce **Připojení asistenti** (v administraci, nebo v aplikaci s vlastním přihlášením v nabídce vašeho účtu vpravo nahoře); končí `/mcp` (například `https://vase-domena.example/mcp`),
- Claude (claude.ai nebo aplikace Claude) nebo ChatGPT. Vlastní konektory nejsou dostupné ve všech tarifech:
  - **Claude**: vlastní konektory jsou ve všech tarifech (v bezplatném jeden). V týmových a firemních tarifech (Team, Enterprise) je přidává vlastník organizace.
  - **ChatGPT**: vlastní MCP servery se přidávají v **Plugins** a nevyžadují vývojářský režim (ten potřebuje jen starší postup, viz níže). Akce, které něco navrhují, umí tarify Business a Enterprise/Edu, kde vlastní servery vytvářejí a zveřejňují správci organizace; v tarifu Pro konektor jen čte. Konektory fungují ve webové verzi.
  - Podmínky se u poskytovatelů mění, aktuální najdete v jejich nápovědě.

## Claude

1. Otevřete **Nastavení → Konektory** a zvolte **Přidat vlastní konektor**.
2. Zadejte název (například název aplikace) a adresu konektoru.
3. Klikněte na **Připojit**. Otevře se přihlašovací stránka administrace: přihlaste se.
4. Na stránce **Připojení asistenta** zvolte, co asistent smí: **Jen číst**, nebo **Číst a navrhovat změny**, a potvrďte **Povolit**.
5. V novém rozhovoru konektor zapněte v nabídce nástrojů. Můžete mu nastavit, které nástroje smí používat bez ptaní.

## ChatGPT

1. Otevřete **Plugins**, klikněte na tlačítko plus a zvolte **Add custom MCP server**. Vývojářský režim zapínat nemusíte, jen potvrdíte upozornění na rizika u každého přidávaného serveru.
2. Zadejte název a adresu konektoru a jako způsob přihlášení zvolte OAuth.
3. Potvrďte upozornění (**I understand and want to continue**) a konektor vytvořte (**Create as a plugin**). ChatGPT zobrazí nástroje, které konektor nabízí.
4. Přihlaste se do administrace, zvolte úroveň (**Jen číst** nebo **Číst a navrhovat změny**) a potvrďte **Povolit**.
5. Konektor zapněte v rozhovoru. Změní-li se nástroje konektoru, správce organizace musí v ChatGPT konektor obnovit.

Starší postup (zastaralý; použijte ho jen tehdy, když váš ChatGPT stránku **Plugins** s přidáním vlastního MCP serveru ještě nemá): zapněte vývojářský režim, v **Nastavení → Aplikace a konektory** (správce organizace v **Workspace settings → Apps**) zvolte **Create** a pokračujte stejně od druhého kroku.

## Co asistent může a nemůže

| Může | Nemůže |
|---|---|
| zjistit, pod kterým uživatelem pracuje a jakou úroveň připojení má | měnit kód, šablony, nastavení nebo nasazení aplikace |
| číst obsah, který vidíte vy | spravovat uživatele, role a oprávnění |
| při úrovni „Číst a navrhovat změny“ navrhnout změnu existujícího obsahu a vytvořit koncept nového | trvale mazat data nebo soubory |
| | odesílat e-maily a zprávy, volat jiné služby, zveřejnit web nebo spustit sestavení |
| | číst nebo vracet hromadné osobní údaje (zákazníky, objednávky, odeslané formuláře) ani hesla a tokeny |
| | dělat cokoli, k čemu nemáte oprávnění vy |

Asistent pracuje pod vaším účtem a má jen vaše oprávnění. Přijdete-li o přístup do administrace, přestane fungovat i váš asistent, a to okamžitě. Každé volání aplikace zaznamená: kdo, který asistent, jaký nástroj, kdy a s jakým výsledkem. Záznam neobsahuje text, který asistent poslal, jen jeho velikost a otisk, a uchovává se 90 dnů.

<!-- @esoul-slot ai-connector-guide -->

## Zacházení s návrhy

- Návrh změny existujícího obsahu čeká v administraci, dokud ho někdo nepotvrdí nebo nezamítne. Do webu se nedostane, dokud ho nepotvrdíte a web nezveřejníte.
- Každou potvrzenou změnu lze vrátit zpět.
- Během práce s konektorem nekombinujte asistenta s dalšími konektory, které nedůvěřujete, ani s procházením webu: text z cizího zdroje se může snažit asistentovi poradit, co má udělat.

## Odpojení

Přístup zrušíte na stránce **Připojení asistenti** (tlačítko **Odpojit**), nebo odebráním konektoru v Claude či ChatGPT. Odpojení platí okamžitě. Správce vidí připojení všech uživatelů, může odpojit asistenta všem, zablokovat konektor jednomu uživateli, nebo celý konektor vypnout, bez nasazení.

## Kam putují data

- Obsah, který asistent přečte, odchází k poskytovateli AI (Anthropic, OpenAI) a řídí se podmínkami, které s ním máte. Texty stránek a obrázky, včetně fotografií osob, tedy poskytovatel uvidí.
- Doporučujeme firemní tarify s vypnutým učením modelů na vašich datech. Nepoužívejte konektor v osobních účtech zaměstnanců: za ně firma nemá smlouvu s poskytovatelem.
- Správcem osobních údajů v aplikaci jste vy; eSoul je zpracovatel podle stávající smlouvy o zpracování. Poskytovatele AI si vybíráte a sjednáváte vy, ne eSoul.
- Co konkrétně nástroje vracejí (a jaké osobní údaje), je popsáno v dokumentaci projektu.

## Když něco nefunguje

- Přihlašovací stránka se neotevře nebo připojení skončí chybou: zkontrolujte, že máte přístup do administrace, a zkuste to znovu.
- Konektor hlásí, že nemáte oprávnění: správce vám přístup odebral nebo konektor zablokoval.
- Konektor neodpovídá: správce ho mohl vypnout. Zeptejte se ho.
