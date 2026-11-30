## E-shop na Lunaru: kdo asistenta připojí

- Asistenta připojují **správci administrace e-shopu**, tedy zaměstnanci, kteří se přihlašují do administrace (`/admin`) a mají příznak správce. Zaměstnanec bez příznaku správce asistenta připojit nemůže; rozšíření na další role je rozhodnutí projektu.
- **Zákazník e-shopu** asistenta nepřipojí nikdy. Jeho zákaznický účet konektor nezná, i kdyby měl stejné číslo jako účet zaměstnance.
- Přihlašujete se přihlašovací stránkou administrace e-shopu. Je-li v administraci vyžadováno dvoufázové ověření, musíte ho mít nastavené dřív, než asistenta připojíte.
- Stránku **Připojení asistenti** najdete v nabídce administrace; zobrazuje se jen správcům a jen když je konektor zapnutý.
- Asistent pracuje pod účtem zaměstnance. Odeberete-li mu příznak správce nebo ho smažete, jeho asistent přestane fungovat okamžitě.

## Práce s katalogem produktů

S připojeným asistentem můžete upravovat texty produktů běžnou řečí, například:

- „Navrhni lepší popis produktu Silniční kolo, česky i anglicky.“
- „Které produkty ještě čekají na schválení změny?“
- „Přidej produkt Dětská helma jako koncept: typ Zboží, standardní sazba DPH, krátký popis.“
- „Zařaď produkt Silniční kolo také do kolekce Akce.“

Asistent nikdy nezmění živý e-shop. **Nový produkt** vznikne jako **koncept**, který zákazníci nevidí. **Změna existujícího produktu** se do produktu vůbec nezapíše: uloží se jako návrh, který v administraci schválíte nebo zamítnete vy. E-shop se změní až ve chvíli, kdy návrh **uplatníte**.

| Může | Nemůže |
|---|---|
| vypsat produkty (název, stav, typ, SKU, zda u nich čeká návrh), kolekce, typy produktů, sazby DPH a jazyky e-shopu | nastavit nebo změnit **cenu** či **sklad**, přidat nebo změnit **obrázky** (ceny a sklad často spravuje účetní nebo skladový systém) |
| přečíst produkt: texty ve všech jazycích, kolekce a varianty (jen kód SKU) | produkt **zveřejnit**, skrýt, smazat nebo změnit jeho stav |
| navrhnout nový **název, popis** (a tam, kde je e-shop má, **SEO titulek a SEO popis**) produktu, vždy pro jeden jazyk; ostatní jazyky se nezmění | cokoli udělat s **objednávkami** a **zákazníky**: nevidí je a nic o nich nevrací |
| navrhnout, do kterých kolekcí produkt patří | změnit typ produktu, sazbu DPH, SKU ani varianty existujícího produktu |
| vytvořit nový produkt jako **koncept**: musí zvolit jeho **typ** a **sazbu DPH** ze seznamu, nic neodhaduje; jeho název, popis a kolekce | schválit vlastní návrh: schvaluje člověk s oprávněním ke správě produktů |

Koncept má jednu variantu se zvolenou sazbou DPH, **bez SKU, ceny a skladu**: ty doplníte vy v administraci, přidáte obrázky a produkt zveřejníte. Asistent kontroluje texty podle stejných pravidel jako administrace: příliš dlouhý text nebo neznámý typ či kolekce znamená, že nic nevznikne a asistent dostane seznam všech problémů. Z popisu se odstraní vše kromě základního formátování (odstavce, tučné písmo, seznamy, odkazy).

### Jak vypadá práce

1. Požádejte asistenta o změnu. Nový produkt vznikne jako koncept (najdete ho v **Produktech** mezi koncepty); u existujícího produktu se uloží návrh a e-shop zůstane, jaký je. Další návrh asistenta pro stejný produkt se do čekajícího návrhu **přidá**: stejné pole a jazyk přepíše dřívější návrh, ostatní zůstanou.
2. V administraci otevřete stránku **Čekající změny** (ve skupině nabídky *Katalog*). U každého návrhu uvidíte, kdo a přes kterého asistenta ho podal, a tlačítkem **Zobrazit změny** u každého pole a jazyka, co je v e-shopu teď a co je navrženo.
3. Návrh buď **Uplatnit** (texty se zapíšou jen do navrženého jazyka, ostatní jazyky zůstanou), nebo **Zamítnout**. Návrhy schvalují zaměstnanci s oprávněním ke správě produktů (správci a další role, které ho mají); asistenta ale připojit mohou jen správci. U rozhodnutí se zaznamená, kdo rozhodl a kdy.
4. Změnil-li se text v e-shopu od chvíle, kdy ho asistent četl (upravil ho někdo v administraci, přepsal ho import), návrh se **neuplatní** a administrace to ukáže: návrh zamítněte a požádejte asistenta o nový, který vyjde z aktuálního textu. Nic se nepřepíše naslepo.
5. Čekající návrh můžete také nechat být: dokud ho neuplatníte, e-shop ho nezná.

Nástroje asistenta nikdy nevracejí objednávky, zákazníky, hesla ani tokeny. O produktech vracejí jejich texty a kolekce, tedy to, co v administraci vidíte i vy, a jména autorů návrhů ve tvaru „zaměstnanec přes asistenta“.
