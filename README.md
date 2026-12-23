# Minos — moderacja komentarzy (WordPress)

Wtyczka WordPress, która wysyła każdy nowy komentarz do automatycznej oceny w usłudze
Minos (brama Wergiliusz) i stosuje odesłany werdykt: publikuje komentarz, publikuje go
z zamaskowanymi fragmentami albo zostawia do ręcznej moderacji. Wtyczka niczego nie ocenia
sama i nigdy nie zgaduje werdyktu.

Licencja: GPL-2.0 lub nowsza (plik `LICENSE`).

## Wymagania

- WordPress 6.0 lub nowszy, PHP 7.4 lub nowszy.
- Klucz API w postaci `wgb2b_…` i sekret webhooka — oba wydaje operator usługi Minos.
  Sekret jest pokazywany tylko raz, przy wydaniu klucza; zapisz go od razu.
- Strona dostępna publicznie przez **HTTPS**, pod nazwą domeny. Brama wysyła werdykty
  wyłącznie na adres `https`, na zarejestrowaną nazwę hosta o publicznym adresie IP.

## Instalacja

1. Pobierz paczkę `minos-moderation.zip` z wydania wtyczki. Paczka zawiera katalog
   `vendor/` z biblioteką klienta — kopia samego repozytorium bez niego nie zadziała.
2. W panelu WordPressa: **Wtyczki → Dodaj nową → Wyślij wtyczkę na serwer**, wskaż plik
   zip i kliknij **Zainstaluj**, a potem **Włącz**.
3. Przejdź do **Ustawienia → Minos**, wpisz klucz API i sekret webhooka, sprawdź pozostałe
   ustawienia i zaznacz **Moderacja włączona**.
4. Przekaż operatorowi **adres webhooka** widoczny na stronie ustawień (patrz niżej).

**Kopia testowa strony** (np. staging) potrzebuje własnego klucza i sekretu — poproś o nie
operatora. Nie wpisuj tam klucza strony produkcyjnej: brama wysyła werdykty zawsze na adres
webhooka zapisany przy kluczu, czyli na stronę produkcyjną, a numery komentarzy obu kopii
się pokrywają, więc werdykt dla komentarza z kopii trafiłby do innego komentarza.

Świeżo zainstalowana wtyczka jest wyłączona i nic nie robi: komentarze działają tak jak
bez niej. Włączona bez poprawnego klucza API lub sekretu webhooka nie wysyła komentarzy,
a każdy nowy komentarz od razu trafia do trybu „Gdy brak werdyktu” (przy fail-closed czeka
na moderatora); komunikat na każdej stronie panelu mówi, czego brakuje.

**Wyłączenie moderacji** (odznaczenie **Moderacja włączona**) zatrzymuje wtyczkę
całkowicie: nie wstrzymuje ani nie wysyła nowych komentarzy, nie ponawia wysyłek, nie
stosuje trybu „Gdy brak werdyktu”, a adres webhooka odpowiada HTTP 404, więc werdykty nie
są przyjmowane. Komentarze, które czekały na werdykt, zostają w kolejce moderacji
WordPressa do decyzji człowieka. **Ponowne włączenie** wysyła te, których nikt w tym czasie
nie rozstrzygnął, do oceny jeszcze raz (jako nową wersję, przez WP-Cron), z nowym czasem
oczekiwania — nie trafiają hurtem do trybu „Gdy brak werdyktu”. Wyłączona wtyczka nadal
usuwa po 30 dniach swoje dane o rozstrzygniętych komentarzach (patrz „Przechowywanie
danych”) i nadal wysyła do bramy wycofanie zgody na przekazywanie tekstów, dopóki brama go
nie potwierdzi (patrz „Zgłaszanie błędnych werdyktów”).

## Adres webhooka

Werdykty przychodzą na adres:

```
https://twoja-domena.pl/wp-json/minos/v1/webhook
```

Dokładny adres Twojej strony jest pokazany w **Ustawienia → Minos** (na stronach bez
przyjaznych odnośników ma postać `…/?rest_route=/minos/v1/webhook`). Operator zapisuje go
przy Twoim kluczu — brama nigdy nie wysyła werdyktu pod adres podany w samym zapytaniu.

Jeśli używasz wtyczki bezpieczeństwa, która blokuje REST API dla niezalogowanych, dopuść
trasę `minos/v1/webhook`. Ta trasa nie wymaga logowania: każde doręczenie jest podpisane
sekretem webhooka, a wtyczka odrzuca (HTTP 401) wszystko, czego podpis się nie zgadza albo
różni się od zegara serwera o więcej niż 5 minut — oraz każde doręczenie, gdy zapisany
sekret nie spełnia warunków formularza (16–256 widocznych znaków ASCII), np. wpisany ręcznie
do bazy. Gdy doręczenia są odrzucane z powodu podpisu, **Ustawienia → Minos** mówi dlaczego:
sekret się nie zgadza albo zegar serwera się spieszy lub spóźnia (i o ile sekund), z liczbą
odrzuconych doręczeń (co najmniej; zapis najwyżej raz na minutę) i czasem ostatniego. Treść
żądania ani podpis nie są zapisywane. Komunikat znika po pierwszym przyjętym werdykcie, po
zmianie sekretu albo po 7 dniach.

W trybie konserwacji WordPressa (plik `.maintenance` w czasie aktualizacji, najwyżej
10 minut) webhook odpowiada HTTP 503, a brama ponawia doręczenie werdyktu do chwili krótko
przed upływem 15 minut od przyjęcia komentarza (przy domyślnych ustawieniach bramy ok.
12 minut); werdykt niedoręczony w tym czasie przepada, a komentarz po czasie
oczekiwania trafia do trybu „Gdy brak werdyktu”. Własna strona konserwacji
(`wp-content/maintenance.php`) musi odpowiadać kodem 503 — inaczej brama uzna doręczenie
za udane i werdykt przepadnie.

## Ustawienia

| Ustawienie | Domyślnie | Znaczenie |
|---|---|---|
| Moderacja włączona | wyłączona | Włącza wstrzymywanie i wysyłanie komentarzy. Bez poprawnego klucza i sekretu nowe komentarze trafiają od razu do trybu „Gdy brak werdyktu”. Po wyłączeniu wtyczka nic nie robi (patrz wyżej). |
| Adres bramy | `https://gateway.wergiliusz.app` | Zmieniaj tylko na polecenie operatora. Wymagane `https://` (`http://` tylko dla `localhost` — do testów z atrapą bramy). |
| Klucz API | — | `wgb2b_…`. Po zapisaniu strona pokazuje tylko jego początek; puste pole przy zapisie zostawia zapisany klucz. Klucza, pod którym przekazano teksty do sprawdzenia, nie da się zmienić przed ich wycofaniem (patrz „Zgłaszanie błędnych werdyktów”). |
| Sekret webhooka | — | Służy wyłącznie do sprawdzania podpisu werdyktów i nigdy nie jest wysyłany. Strona pokazuje tylko jego początek. |
| Profil oceny | `forum_adult` | `forum_adult` — forum dla dorosłych; `forum_teen` — forum dla dzieci i młodzieży. Klucz musi mieć dostęp do wybranego profilu. |
| Gdy brak werdyktu | fail-closed | Co zrobić z komentarzem bez werdyktu: **fail-open** — opublikować, **fail-closed** — zostawić do ręcznej moderacji. Patrz niżej. |
| Czas oczekiwania na werdykt | 20 min (od 20 do 1440) | Po tym czasie komentarz bez werdyktu trafia do trybu „Gdy brak werdyktu”. Brama próbuje doręczyć werdykt do chwili krótko przed upływem 15 minut od przyjęcia komentarza (przy domyślnych ustawieniach bramy ok. 12 minut), stąd najmniej 20 minut. Werdykt, który nadejdzie później, też jest stosowany, jeśli nikt wcześniej nie zdecydował o komentarzu (patrz „Spóźniony werdykt”). |
| Komentarz ocenzurowany | opublikuj wersję zamaskowaną | Opublikować tekst z fragmentami zastąpionymi znakami `█` albo zostawić komentarz do ręcznej moderacji. Oryginał zostaje zachowany w danych komentarza. Komentarz dłuższy niż 3000 znaków, komentarz z formatowaniem lub odnośnikami i komentarz, którego wersja zamaskowana nie pasuje do wysłanego tekstu, zawsze zostaje do moderacji (z wersją zamaskowaną w kolumnie **Minos**). |
| Komentarz zablokowany | zostaw do ręcznej moderacji | Zostawić do moderacji albo oznaczyć jako spam. Komentarz z sygnałem wsparcia zawsze zostaje do moderacji (patrz „Sygnał wsparcia”). |
| Przekazuj tekst do sprawdzenia przez człowieka | **wyłączone** | Zgoda na wysyłanie **tekstu komentarza** razem ze zgłoszeniem błędnego werdyktu — patrz „Zgłaszanie błędnych werdyktów”. Włącza ją wyłącznie człowiek, nigdy instalacja ani aktualizacja. Wyłączenie cofa zgodę. |
| Pokazuj informację | włączona | Informacja pod formularzem komentarza (RODO), patrz niżej. |
| Treść informacji | tekst domyślny | Zwykły tekst; puste pole oznacza tekst domyślny. |

## Jak to działa

1. Czytelnik wysyła komentarz. WordPress stosuje najpierw własne reguły (ręczne
   zatwierdzanie, słowa kluczowe, liczba odnośników, filtry antyspamowe), a wtyczka — jako
   ostatnia — **wstrzymuje** komentarz i od razu wysyła go do oceny (co wydłuża wysłanie
   komentarza najwyżej o 10 sekund). Jeśli brama kazała właśnie poczekać, komentarz nie jest
   wysyłany od razu, tylko po przerwie, przez WP-Cron (patrz „Fail-open i fail-closed”).
2. Brama przyjmuje komentarz (HTTP 202) i odsyła werdykt później na adres webhooka —
   próbuje go doręczyć do chwili krótko przed upływem 15 minut od przyjęcia komentarza
   (przy domyślnych ustawieniach bramy ok. 12 minut). Ile to trwa na Twojej stronie,
   pokazuje sekcja „Ostatnie 7 dni” w **Ustawienia → Minos** (patrz „Dziennik i błędy”).
3. Wtyczka sprawdza podpis i stosuje werdykt:
   - **bezpieczne** — publikuje komentarz;
   - **ocenzurowane** — publikuje wersję z zamaskowanymi fragmentami albo zostawia
     komentarz do moderacji (ustawienie); do moderacji trafia też wtedy, gdy brama nie
     odesłała wersji zamaskowanej, gdy wersja zamaskowana nie ma dokładnie długości
     wysłanego tekstu albo zmienia w nim coś poza zakrytymi znakami, gdy komentarz ma
     formatowanie lub odnośniki, gdy WordPress sam wstrzymałby komentarz, gdy moderator
     zdążył zmienić treść albo gdy WordPress nie zapisał wersji zamaskowanej (wtedy
     w kolumnie **Minos** pojawia się informacja o błędzie zapisu) — oryginał nigdy nie
     jest publikowany zamiast wersji zamaskowanej, a wersję zamaskowaną komentarza
     wstrzymanego widać w kolumnie **Minos**;
   - **zablokowane** — zostawia do moderacji albo oznacza jako spam (ustawienie);
     komentarz z sygnałem wsparcia zawsze zostaje do moderacji;
   - **nieocenione** — tryb „Gdy brak werdyktu”.
4. Werdykt i kategorie (np. `wulgaryzmy`, `spam`) widać w kolumnie **Minos** na liście
   komentarzy.

**Komentarze dłuższe niż 3000 znaków** brama ocenia na podstawie pierwszych 3000 znaków,
więc żaden werdykt nie obejmuje całości. Dlatego werdykt „bezpieczne” traktowany jest jak
„nieocenione” (tryb „Gdy brak werdyktu”: przy fail-closed komentarz zostaje do moderacji
z informacją „wpis dłuższy niż 3000 znaków — oceniono początek”, przy fail-open zostaje
opublikowany), „ocenzurowane” zawsze zostawia komentarz do moderacji, a „zablokowane”
działa jak zwykle.

Zasady, które obowiązują zawsze:

- **Wtyczka nie publikuje komentarza, który WordPress sam by wstrzymał.** Jeśli ustawienia
  dyskusji wymagają ręcznego zatwierdzania, komentarz zostaje w moderacji także po
  werdykcie „bezpieczne” — Minos dodaje kontrolę, nigdy jej nie usuwa. Tak samo komentarz,
  który ktoś z prawem moderacji (także integracja) tworzy za inną osobę przez REST API od razu
  jako wstrzymany (`status: hold`): zostaje oceniony, ale opublikować może go tylko człowiek.
- **Decyzja człowieka wygrywa.** Jeśli moderator zatwierdził, usunął albo oznaczył
  komentarz jako spam, zanim przyszedł werdykt, wtyczka tylko zapisuje werdykt. Komentarz,
  który moderator sam wstrzymał z powrotem (np. po zatwierdzeniu albo po przywróceniu
  z kosza), zostaje wstrzymany i werdykt już go nie zmieni. Wycofanie zatwierdzenia
  komentarza, który i tak czeka w moderacji (działanie zbiorcze na liście komentarzy), nie
  zmienia w WordPressie niczego i wtyczka się o nim nie dowie, więc werdykt nadal może taki
  komentarz opublikować: żeby temu zapobiec, przenieś go do spamu albo do kosza. Sygnał
  wsparcia działa także wtedy (patrz „Sygnał wsparcia”).
- **Spóźniony werdykt.** Jeśli przy fail-open komentarz został opublikowany bez werdyktu
  (minął czas oczekiwania), a werdykt nadejdzie później, wtyczka go stosuje: „zablokowane”
  przenosi komentarz do moderacji, „ocenzurowane” działa zgodnie z ustawieniem. Nie robi
  tego, jeśli w międzyczasie ktoś zmienił status komentarza; edycję opisuje rozdział
  „Edycja komentarza”. Komentarz z sygnałem wsparcia zostaje opublikowany (przy
  ustawieniu „opublikuj wersję zamaskowaną” — w wersji zamaskowanej, jeśli ta pasuje),
  a decyzję podejmuje moderator. Komentarz, który po upływie czasu oczekiwania został
  w moderacji (fail-closed), dostaje spóźniony werdykt tak, jakby przyszedł na czas —
  np. „bezpieczne” go publikuje — także tylko wtedy, gdy nikt nie zmienił jego statusu.
  Drugiego e-maila o tym samym wstrzymanym komentarzu moderator nie dostaje, chyba że
  werdykt niesie sygnał wsparcia.
- **Werdykt dotyczy tylko wysłanego tekstu.** Przed zastosowaniem każdego werdyktu wtyczka
  sprawdza, czy komentarz nadal ma tekst, który wysłała do oceny. Jeśli nie, werdykt nie
  jest stosowany, a komentarz zostaje wstrzymany i wysłany ponownie.
- **Nie są wysyłane:** komentarze użytkowników, którzy mogą moderować komentarze
  (administratorzy, redaktorzy), komentarze oznaczone już przez WordPressa lub inną
  wtyczkę jako spam albo przeniesione do kosza, a także pingbacki, trackbacki i inne typy
  komentarzy (np. recenzje produktów).
- **Powiadomienia e-mail:** moderator nie dostaje wiadomości „komentarz czeka na
  moderację” o komentarzu, który czeka tylko na werdykt. Wiadomość przychodzi dopiero
  wtedy, gdy po werdykcie komentarz zostaje w moderacji; autor wpisu dostaje jedno
  powiadomienie o opublikowanym komentarzu, tak jak bez wtyczki. To powiadomienie wysyła
  WordPress w chwili publikacji, więc gdy publikuje werdykt, e-mail wychodzi w trakcie
  obsługi doręczenia przez webhook (wiadomość dla moderatora wysyła WP-Cron).
- **Zamaskowany tekst** jest publikowany jako zwykły tekst i tylko w miejsce komentarza,
  który sam jest zwykłym tekstem: wersja zamaskowana musi mieć dokładnie tyle znaków, ile
  wysłany tekst, i różnić się od niego wyłącznie znakami `█`. Komentarz z formatowaniem
  (pogrubienie, cytat, odnośnik) trafia do moderatora, a zamaskowany tekst widać
  w kolumnie **Minos**.

## Edycja komentarza

- **Komentarz czekający na werdykt** (albo taki, któremu werdykt nie nadszedł w czasie
  oczekiwania — wstrzymany przy fail-closed albo opublikowany przy fail-open), którego
  tekst ktoś zmieni, jest wysyłany do oceny ponownie jako nowa wersja (`wp:<numer>.1`,
  `wp:<numer>.2`…), z nowym czasem oczekiwania. Komentarz opublikowany przy fail-open
  wraca na czas tej oceny do moderacji. Werdykt dla wcześniejszej wersji nie zmienia już
  niczego.
- Tak samo działa edycja przez moderatora: dopóki komentarz nie został oceniony, wtyczka
  ocenia jego aktualny tekst, bo w WordPressie komentarze edytują tylko moderatorzy
  i autorzy wpisów, a werdykt dotyczy wyłącznie tekstu, który brama widziała.
- **Komentarz już oceniony** (bezpieczny, ocenzurowany, zablokowany) po edycji nie jest
  wysyłany ponownie: zmiana treści po werdykcie jest decyzją osoby, która ją wprowadziła.
- Zmiana samych danych autora (bez zmiany tekstu) niczego nie wysyła.

## Fail-open i fail-closed

Komentarz nie dostaje werdyktu, gdy brama odpowie „nieocenione”, gdy werdykt nie nadejdzie
w czasie oczekiwania, gdy brama odrzuci komentarz z powodu błędu konfiguracji (np. zły
klucz) albo gdy komentarz nie ma tekstu do oceny (np. sam odnośnik bez treści albo sam
obrazek — także z opisem `alt` lub `title`, bo brama nie ocenia obrazów, a werdykt o samym
opisie dotyczyłby czegoś, czego nie widziała; niewidoczne znaki, np. spacja o zerowej
szerokości albo samotny znak łączący bez litery, do której mógłby się dołączyć, nie są
tekstem (litera z akcentem nim jest); taki komentarz nie jest wysyłany, a kolumna
**Minos** podaje powód „brak tekstu do oceny”), albo gdy wtyczka nie zdoła odczytać całego
tekstu komentarza (np. znaczniki tak złożone, że przekraczają limit wyrażeń regularnych
PHP) — wtedy nie wysyła niczego w jego miejsce, nawet odczytanej części, a kolumna
**Minos** podaje powód „nie udało się odczytać całego tekstu komentarza”. Wtedy:

- **fail-closed** (domyślnie) — komentarz zostaje do ręcznej moderacji (werdykt, który
  nadejdzie po czasie oczekiwania, zostanie jeszcze zastosowany — patrz „Spóźniony werdykt”);
- **fail-open** — komentarz zostaje opublikowany (o ile WordPress sam by go opublikował).

**Ponawianie.** Gdy brama każe poczekać — odmowa HTTP 429 (limit minutowy, dzienny lub
„w toku” klucza, wspólny limit usługi, pełna kolejka), błąd HTTP 5xx, przekroczenie czasu
(HTTP 408) albo brak odpowiedzi — a także po odpowiedzi 2xx innej niż 202 (za przyjęcie
komentarza wtyczka uznaje tylko odpowiedź 202 bramy; inną odpowiedź 2xx dał ktoś po drodze),
wtyczka wstrzymuje **wszystkie** wysyłki do chwili wskazanej przez bramę, a bez niej na
rosnącą przerwę (1, 2, 4… minuty, najwyżej godzina); przerwa trwa najwyżej dobę, a potem wtyczka pyta bramę znowu. Zmiana klucza API, sekretu
webhooka, adresu bramy albo wyłączenie lub włączenie moderacji kończy przerwę od razu. Limity bramy liczą zapytania, nie
komentarze, a każda odmowa spowodowana przez klucz zużywa jego limit, więc w czasie przerwy
nowy komentarz nie jest wysyłany przy dodaniu: czeka wstrzymany, a po przerwie WP-Cron
wysyła zaległe komentarze razem, do 20 w jednym zapytaniu. Komentarz, którego brama nie
wymieni w odpowiedzi jako przyjętego, jest ponawiany osobno; komentarz, który brama odrzuci
jako wadliwy, trafia do trybu „Gdy brak werdyktu”, a pozostałe z tego zapytania są
wysyłane ponownie od razu. Inne odmowy (np. zły klucz, brak webhooka, niedozwolony profil)
nie są ponawiane: to błąd konfiguracji (patrz niżej). Ponowienia trwają do upływu czasu
oczekiwania. Jeśli brama zapowiada, że nie przyjmie komentarzy aż do chwili po upływie
czasu oczekiwania (np. przy wyczerpanym dziennym limicie zapytań klucza), komentarz od
razu trafia do trybu „Gdy brak werdyktu” — bez 20 minut czekania; dotyczy to także
komentarzy dodanych w czasie takiej przerwy.

Odpowiedź HTTP 503 z kodem `klucz_odtwarzany`, `magazyn_kluczy_nieuzgodniony` albo
`magazyn_niedostepny` (magazyn kluczy bramy jest chwilowo niedostępny) to też tylko przerwa,
a nie błąd klucza: komentarz czeka, a po czasie wskazanym przez bramę wtyczka wysyła go
ponownie z tym samym kluczem. Nie zmieniaj wtedy klucza i nie proś o nowy.

**Komunikat o przerwie.** Dopóki trwa przerwa, na każdej stronie panelu (także na liście
komentarzy i w **Ustawienia → Minos**) widać komunikat, do której godziny wtyczka nie
wysyła komentarzy, dlaczego (wyczerpany dzienny limit zapytań klucza, przeciążenie bramy
albo kod odpowiedzi bramy, np. `limit_minutowy_klucza`) i co się z nimi do tego czasu
dzieje. Komunikat znika o tej godzinie, po pierwszym przyjętym komentarzu albo po zmianie
klucza, sekretu, adresu bramy lub przełącznika moderacji; nie zawiera klucza ani treści
odpowiedzi bramy.

Ponowienia, limit czasu i powiadomienia e-mail działają przez WP-Cron (co 5 minut; jeden
przebieg wysyła najwyżej 5 zapytań, do 20 komentarzy w każdym). Na
stronach o bardzo małym ruchu albo z wyłączonym WP-Cron (`DISABLE_WP_CRON`) ustaw
systemowe zadanie cron wywołujące `wp-cron.php` — inaczej mogą się opóźniać.

## Co jest wysyłane do bramy, a co nigdy

Wysyłane są wyłącznie:

- identyfikator komentarza w postaci `wp:<numer>` (sam numer, bez treści), a dla tekstu
  zmienionego przed oceną `wp:<numer>.<wersja>`;
- tekst komentarza bez znaczników HTML, razem z tekstem atrybutów `title` i `alt`
  (czytelnik też go widzi; sam opis obrazka bez innego tekstu nie jest wysyłany), z granicami akapitów, cytatów, list i nagłówków jako nowymi
  wierszami (tak jak widzi je czytelnik) — **pierwsze 3000 znaków**: dłuższy komentarz jest oceniany na
  podstawie pierwszych 3000 znaków, a dalsza część nie jest oceniana (patrz „Jak to
  działa”);
- wybrany profil oceny;
- sygnały antyspamowe: liczba odnośników w komentarzu, domeny tych odnośników (najwyżej
  10, np. `example.com.pl`, tylko z treści komentarza) i to, czy to pierwszy zatwierdzony
  komentarz autora. Odnośnik to cel linku albo adres wpisany w tekście; adres obrazka nie
  jest odnośnikiem i nie jest wysyłany.

**Nigdy nie są wysyłane:** imię lub pseudonim autora, adres e-mail, adres IP,
identyfikator użytkownika, adres strony autora ani dane przeglądarki. Adres e-mail służy
tylko do lokalnego sprawdzenia „czy to pierwszy komentarz” i nie opuszcza serwera.

Osobno, dopiero po decyzji moderatora, wysyłane są zgłoszenia błędnych werdyktów: etykiety
i numer komentarza, a jego tekst tylko za zgodą — patrz „Zgłaszanie błędnych werdyktów”.

Klucz API trafia wyłącznie do bramy (nagłówek `X-Gateway-Key`). Klucz i sekret nigdy nie
pojawiają się w dzienniku ani w komunikatach — strona ustawień pokazuje tylko ich
początek.

## Zgłaszanie błędnych werdyktów

Gdy moderator zdecyduje inaczej niż brama, wtyczka zgłasza jej to jako błędny werdykt. Brama
liczy takie zgłoszenia, żeby mierzyć, jak często się myli.

**Co jest zgłaszane.** Dwie decyzje osoby, która może moderować komentarze:

- **zatwierdzenie** komentarza, który brama zablokowała (`zablokowane` → `bezpieczne`);
- **zdjęcie ze strony** komentarza, który brama przepuściła — cofnięcie zatwierdzenia,
  oznaczenie jako spam, przeniesienie do kosza albo usunięcie na stałe z pominięciem kosza
  (`bezpieczne` lub `ocenzurowane` → `zablokowane`).

Jedna decyzja to jedno zgłoszenie: dalsza droga tego samego komentarza (ze spamu do kosza,
opróżnienie kosza) niczego nie dodaje, a odwrócenie decyzji i ponowne jej podjęcie to nowa
decyzja. **Nie są zgłaszane:** komentarze bez werdyktu („nieocenione”, po czasie
oczekiwania), działania samej wtyczki i WP-Cron, decyzje osób bez prawa moderowania (także
autora wpisu, który usuwa komentarz pod własnym wpisem), decyzje o własnym komentarzu,
komentarze znikające razem z usuwanym wpisem, zatwierdzenie komentarza „ocenzurowane”
wstrzymanego do moderacji, zdjęcie komentarza dłuższego niż 3000 znaków (brama oceniła tylko
początek) ani nic, gdy moderacja jest wyłączona. Wtyczka nie zna powodu decyzji: komentarz
usunięty z innego powodu niż jego treść (np. na prośbę autora) też zostanie zgłoszony, podobnie
jak komentarz, który w czasie sesji moderatora przeniesie do spamu inna wtyczka.

**Co opuszcza stronę bez zgody:** identyfikator komentarza (`wp:<numer>`), oznaczenie wersji
werdyktu, etykieta bramy (kwalifikacja i kategoria), etykieta wynikająca z decyzji moderatora
i profil oceny. Żadnego tekstu, żadnych danych autora ani moderatora.

**Co dochodzi za zgodą** („Przekazuj tekst do sprawdzenia przez człowieka”, domyślnie
**wyłączone**): tekst komentarza dokładnie taki, jaki został oceniony (najwyżej 3000 znaków).
Trafia do bramy, a ona przekazuje go do sprawdzenia przez człowieka po stronie usługi Minos
i sama go nie zachowuje. Tekst może zawierać dane osobowe, które ktoś w nim wpisał. Tekst
komentarza zmienionego po ocenie nie jest wysyłany (zgłoszenie idzie bez niego). Zgoda jest
sprawdzana w chwili decyzji i jeszcze raz w chwili **wysłania**. Zanim ją włączysz, uzupełnij
politykę prywatności strony i — jeśli masz własny tekst informacji pod formularzem — także ten
tekst.

**Wysyłka i ponawianie.** Zgłoszenia wysyła WP-Cron (co 5 minut), nigdy w trakcie działania
moderatora. Odpowiedź HTTP 200 kończy sprawę; jeśli brama poda przy tym, że tekst nie został
przyjęty do sprawdzenia (`odrzucone`), strona ustawień mówi, że tekst przepadł. Po odpowiedzi
429, 408, 5xx albo jej braku to samo zgłoszenie jest ponawiane po czasie podanym przez bramę,
a bez niego po 1, 2, 4… minutach, najwyżej po godzinie — do 30 dni od decyzji, potem jest
usuwane. Każda inna odmowa to błąd konfiguracji: zgłoszenie nie jest ponawiane, a administrator
widzi komunikat z kodem. Przy wyłączonej moderacji zgłoszenia czekają (też do 30 dni).

**Cofnięcie zgody.** Wyłączenie ustawienia usuwa teksty z czekających zgłoszeń i wysyła do
bramy wycofanie wszystkich przekazanych tekstów (przez WP-Cron, zwykle w kilka minut). Wtyczka
ponawia je — także przy wyłączonej moderacji — aż brama je potwierdzi; strona ustawień
pokazuje, że czeka. O każdym nieudanym wycofaniu administrator widzi komunikat w panelu,
z kodem i z tym, co zostało do zrobienia; gdy brama je odrzuci, wtyczka próbuje dalej co
godzinę. Wycofanie kończy się bez potwierdzenia tylko wtedy, gdy nie ma już czym go wysłać:
gdy brama odpowiada, że nie zna klucza (`401`, `brak_klucza`), jeszcze 30 dni po pierwszej
takiej odpowiedzi, albo 30 dni po tym, jak wtyczka zauważyła podmianę klucza poza stroną
ustawień. Mówi o tym komunikat i wpis `wycofanie_porzucone` w dzienniku, a teksty zostają
u recenzentów do końca ich okresu przechowywania, chyba że operator usunie je ręcznie. Zgoda
wyłączona inaczej niż na stronie ustawień (np. przez przywrócenie kopii bazy) działa tak samo:
wycofanie wysyła najbliższy przebieg WP-Cron.
Tekst **jednego** komentarza moderator wycofa odnośnikiem „Minos: wycofaj tekst ze
sprawdzania” pod komentarzem na liście komentarzy (widać go do 30 dni po przekazaniu tekstu,
dopóki komentarz istnieje).

**Zanim klucz zostanie zmieniony albo unieważniony, wyłącz zgodę i poczekaj na potwierdzenie.**
Klucz wycofuje tylko teksty przekazane pod nim, a unieważniony nie wycofa niczego — teksty
zostają wtedy u recenzentów do końca ich okresu przechowywania. Dlatego strona ustawień nie
przyjmie nowego klucza, dopóki teksty przekazane pod obecnym nie są wycofane (chyba że brama
sama odpowiedziała na wycofanie, że obecnego klucza nie zna). Tekst, którego brama nie
przekazała dalej, klucza nie blokuje, a taki, na który nie było odpowiedzi — blokuje, bo mógł
dotrzeć. Klucz podmieniony poza stroną ustawień oznacza wycofanie wszystkiego, co przekazano
pod poprzednim, także przy włączonej zgodzie: czeka ono na poprzedni klucz najwyżej 30 dni,
a komunikat w panelu mówi, co zrobić.

## Informacja pod formularzem (RODO)

Pod formularzem komentarza wtyczka pokazuje informację (domyślnie):

> Komentarze są automatycznie sprawdzane przez usługę Minos. Do oceny przesyłamy tekst
> komentarza (najwyżej 3000 znaków), liczbę linków i ich domeny oraz informację, czy to
> pierwszy komentarz autora — nigdy imienia, adresu e-mail ani adresu IP. Tekst czeka na
> ocenę w kolejce usługi najwyżej 30 minut, a gdy ocena się nie powiedzie, jego fragment
> może pozostać w zaszyfrowanym dzienniku błędów do 72 godzin. Szczegóły w polityce
> prywatności tej strony.

Gdy włączona jest zgoda „Przekazuj tekst do sprawdzenia przez człowieka”, domyślna informacja
kończy się dodatkowym zdaniem:

> Gdy moderator uzna automatyczną ocenę za błędną, tekst komentarza może zostać przekazany do
> sprawdzenia przez człowieka po stronie usługi Minos.

Tekst można zmienić albo wyłączyć w ustawieniach. Nie jest pokazywany osobom, których
komentarze nie są wysyłane (moderatorom), ani wtedy, gdy moderacja jest wyłączona albo
brakuje poprawnego klucza API lub sekretu webhooka. Uzupełnij też politykę prywatności strony
o informację o automatycznej ocenie komentarzy.

**Jeśli wpisałeś własny tekst informacji, przejrzyj go.** Wtyczka go nie zmienia.
Wcześniejszy tekst domyślny mówił, że do usługi trafia wyłącznie treść komentarza i że
treść nie jest przechowywana po ocenie — to nieprawda: wysyłane są też liczba linków,
ich domeny i informacja o pierwszym komentarzu, tekst czeka w kolejce do 30 minut, a jego
fragment może pozostać w dzienniku błędów do 72 godzin. Tekst domyślny czeka jeszcze na
ostateczne brzmienie uzgodnione z polityką prywatności usługi Minos.

## Przechowywanie danych

Przy komentarzu (w danych `_minos_*`) wtyczka przechowuje: stan oceny, werdykt i kategorie,
sygnał wsparcia, oryginał komentarza opublikowanego w wersji zamaskowanej, wersję
zamaskowaną komentarza wstrzymanego do moderacji, ostatnią decyzję moderatora (samą etykietę,
bez tego, kto ją podjął) oraz dane techniczne (czasy, profil, wersja werdyktu, skrót
wysłanego tekstu). **30 dni po rozstrzygnięciu** komentarza (werdykt albo tryb „Gdy brak
werdyktu”) wtyczka usuwa wszystkie te dane — także oryginał — co godzinę, przez WP-Cron,
również gdy moderacja jest wyłączona (ale nie gdy wtyczka jest dezaktywowana — patrz
„Wyłączenie i usunięcie”). Sam komentarz zostaje bez zmian: wersja zamaskowana
pozostaje opublikowana, a kolumna **Minos** pokazuje odtąd „—”. Dane komentarzy, które
wciąż czekają na werdykt, nie są usuwane.

Przy komentarzu, którego tekst wyszedł do bramy ze zgłoszeniem błędnego werdyktu, wtyczka
zapisuje osobny znacznik (`_minos_przekazany`: czas przekazania, skrót klucza i identyfikator
komentarza w zgłoszeniu, nigdy tekst ani sam klucz). Służy do wycofania tekstu tego jednego
komentarza. Wtyczka trzyma go **30 dni od ostatniego przekazania tekstu**, a nie od rozstrzygnięcia
komentarza — bez względu na to, co stało się ze zgłoszeniem, zgodą, kluczem i wycofaniem.
Znika wcześniej, gdy moderator wycofa ten tekst, gdy brama potwierdzi wycofanie wszystkich
przekazanych tekstów, gdy odpowie, że tekst nie trafił do sprawdzenia, albo razem z komentarzem.
Usuwa go to samo cogodzinne zadanie WP-Cron, w pierwszym przebiegu po upływie tego czasu (gdy
zaległych jest więcej niż 200 — w kolejnych), a przy dezaktywowanej wtyczce dopiero po jej
ponownej aktywacji. Usunięcie wtyczki kasuje wszystkie znaczniki od razu. Znacznik bez
zapisanego czasu (albo z czasem z przyszłości, gdy zegar serwera był zły) dostaje bieżący czas
w pierwszym takim przebiegu i znika 30 dni po nim, a zapis, który nie wskazuje żadnego tekstu,
jest w nim usuwany.

Zgłoszenia błędnych werdyktów czekające na wysłanie (z tekstem komentarza tylko przy włączonej
zgodzie) leżą w opcjach WordPressa `minos_moderation_report_*`: znikają od razu po przyjęciu
przez bramę, a najpóźniej 30 dni po decyzji — także wtedy, gdy komentarz usunięto wcześniej.
Wycofania zgody (`minos_moderation_withdrawal_*`) zostają do potwierdzenia przez bramę i 30 dni
po nim, a informacja, że pod danym kluczem przekazano teksty (`minos_moderation_relayed_*`:
czas i skrót klucza, nigdy sam klucz ani tekst) — do potwierdzonego wycofania. Tekst już
przekazany do sprawdzenia przechowuje usługa Minos według własnych zasad, nie wtyczka.

## Sygnał wsparcia

Gdy komentarz wskazuje na możliwe samookaleczenie, brama dołącza sygnał wsparcia —
niezależnie od werdyktu (komentarz może zostać opublikowany). Wtyczka zaznacza go
w kolumnie **Minos** i pokazuje powiadomienie na liście komentarzy. **Wtyczka nie może
skontaktować się z autorem** (brama nie otrzymuje żadnych danych kontaktowych) — to Ty
decydujesz, czy odpowiedzieć, np. z informacją o telefonie zaufania 116 123 (dorośli) lub
116 111 (dzieci i młodzież).

Komentarza z sygnałem wsparcia wtyczka nigdy sama nie usuwa, nie oznacza jako spam ani nie
zdejmuje ze strony: zostaje wstrzymany albo opublikowany, dopóki nie zdecyduje człowiek.
Werdykt „zablokowane” zostawia go do moderacji także przy ustawieniu „oznacz jako spam”,
a spóźniony werdykt nie cofa publikacji przy fail-open. Wiadomość e-mail do moderatora
o komentarzu czekającym na moderację zawiera wtedy informację o sygnale wsparcia. Komentarz
opublikowany z sygnałem wsparcia nie wywołuje e-maila (WordPress powiadamia moderatorów
tylko o komentarzach oczekujących) — widać go w kolumnie **Minos** i w powiadomieniu na
liście komentarzy. Autor komentarza nie dostaje żadnej wiadomości o sygnale wsparcia:
WordPress wysyła e-mail do moderatora także autorowi wpisu, więc wtyczka usuwa z odbiorców
tego e-maila adres autora komentarza (adres podany przy komentarzu i obecny adres jego
konta), np. gdy autor komentuje własny wpis. Gość, który wpisze przy komentarzu adres
e-mail strony (z Ustawienia → Ogólne, wielkość liter bez znaczenia), sam zdejmuje ten adres
z listy odbiorców. Jeśli po usunięciu nie zostaje nikt (np. taki komentarz pod wpisem
administratora, którego WordPress powiadamia tylko pod adresem strony), e-mail nie jest
wysyłany wcale — świadomie: komentarz i tak czeka wstrzymany w kolejce moderacji
z sygnałem w kolumnie **Minos**.

Sygnał wsparcia działa zawsze, także w werdykcie, którego wtyczka już nie stosuje: gdy
przychodzi po decyzji moderatora (komentarz zatwierdzony, wstrzymany, oznaczony jako spam,
przeniesiony do kosza albo zmieniony) albo po zmianie treści komentarza. Taki werdykt nie zmienia statusu ani treści komentarza. Jeśli komentarz
wciąż na niego czekał (moderator zdecydował, zanim werdykt nadszedł), wtyczka zapisuje
werdykt i kategorie, jak mówi zasada „Decyzja człowieka wygrywa”; werdykt, na który
komentarz już nie czeka (moderator zdecydował po upływie czasu oczekiwania albo sam wstrzymał
komentarz z powrotem, treść się zmieniła), nie zapisuje nawet kategorii. W obu przypadkach wtyczka zapisuje sygnał
wsparcia z dopiskiem, że nadszedł po decyzji moderatora, widoczny w kolumnie **Minos**
i w powiadomieniu na liście komentarzy.
O komentarzu, który nadal jest wstrzymany, moderator dostaje też e-mail z informacją
o sygnale. Powtórzone doręczenie tego samego werdyktu niczego nie dubluje.

Sygnał dotyczy osoby, nie jednej wersji tekstu: komentarz, który dostał go w werdykcie dla
wcześniejszej wersji, jest traktowany jak komentarz z sygnałem przy każdym następnym
werdykcie. Świadomie także wtedy, gdy nowa wersja dostanie werdykt bez sygnału: spóźnione
„zablokowane” nie zdejmuje ze strony jej publikacji przy fail-open, a „zablokowane” na czas
zostawia ją do moderacji zamiast oznaczać jako spam — decyduje moderator.

## Dziennik i błędy

**Ostatnie 7 dni.** Strona **Ustawienia → Minos** pokazuje, ile komentarzy rozstrzygniętych
w ciągu ostatnich 7 dni dostało werdykt „bezpieczne”, „ocenzurowane” i „zablokowane”, a ile
trafiło do trybu „Gdy brak werdyktu” (w tym ile dlatego, że werdykt nie nadszedł w czasie
oczekiwania), oraz ile czasu mija od przyjęcia komentarza przez bramę do werdyktu: medianę
(P50) i 95. percentyl (P95), liczone dla komentarzy ocenionych, także dla werdyktu, który
nadszedł po publikacji przy fail-open. Liczby powstają z danych, które wtyczka i tak
przechowuje przy komentarzach (patrz „Przechowywanie danych”), przy każdym otwarciu strony:
bez treści komentarzy, bez dodatkowych zapytań do bramy i bez zapisywania czegokolwiek.

Strona **Ustawienia → Minos** pokazuje też ostatnie błędy: czas, kod HTTP, kod błędu bramy
i numer komentarza — nigdy treść. Gdy brama odrzuca komentarze z powodu konfiguracji
(np. `brak_klucza`, `brak_webhooka`, `profil_niedozwolony`), w panelu pojawia się
komunikat z podpowiedzią; znika po pierwszym przyjętym komentarzu.

Jeśli przy jednym komentarzu zawiedzie inna wtyczka (jej kod zgłosi błąd w trakcie
publikacji, wysyłki albo powiadomienia), Minos zapisuje w dzienniku tylko krok i numer
komentarza — bez treści błędu, która mogłaby zawierać tekst komentarza — i obsługuje
pozostałe komentarze dalej. Ten komentarz czeka: krok zostaje powtórzony w następnym
przebiegu WP-Cron albo przy ponownym doręczeniu werdyktu przez bramę. Przy fail-open
komentarz, który WordPress zdążył opublikować, zostaje opublikowany; dokończenie zapisu
następuje w kolejnym przebiegu. Tak samo wtyczka traktuje zapis, którego baza danych nie
przyjęła: webhook odpowiada wtedy błędem (HTTP 500) zamiast potwierdzenia, więc brama
doręcza werdykt ponownie i nie przepada on po cichu.

## Wyłączenie i usunięcie

- **Wyłączenie moderacji** w ustawieniach zatrzymuje wtyczkę (patrz „Instalacja”).
- **Dezaktywacja** zatrzymuje zadania WP-Cron. Komentarze czekające na werdykt zostają
  w moderacji, ustawienia zostają zachowane. Zatrzymuje też usuwanie danych po 30 dniach:
  dane `_minos_*` (także oryginały komentarzy opublikowanych w wersji zamaskowanej)
  zostają do ponownej aktywacji, która wznawia usuwanie, albo do usunięcia wtyczki, które
  kasuje je wszystkie. Uwzględnij to w polityce prywatności, jeśli dezaktywujesz wtyczkę
  na dłużej. Jeśli zgoda na przekazywanie tekstów jest włączona albo jakiś tekst już
  przekazano, dezaktywacja próbuje raz (najwyżej 10 sekund) wycofać wszystkie przekazane
  teksty; od jej początku żaden tekst już nie wychodzi. Wycofanie, którego brama nie
  potwierdzi, czeka do ponownej aktywacji. Jeśli jakieś teksty mogły zostać u recenzentów,
  administrator dostaje e-mail (na adres z Ustawienia → Ogólne), a dziennik wtyczki wpis
  `wycofanie_niepotwierdzone`.
- **Przed usunięciem** wyłącz zgodę na przekazywanie tekstów (jeśli była włączona) i poczekaj,
  aż ze strony ustawień zniknie informacja o czekającym wycofaniu. Samo usuwanie też próbuje
  wycofać wszystko — zawsze, gdy klucz jest ustawiony, także przy wyłączonej zgodzie i bez
  zapisu o przekazanym tekście, bo zapis mógł zniknąć po odtworzeniu bazy z kopii zapasowej.
  Wysyła jedno zapytanie i czeka na odpowiedź **najwyżej 10 sekund**. Nie
  blokuje to usunięcia — jeśli brama nie potwierdzi, nikt już wycofania nie ponowi, a przekazane
  teksty zostają u recenzentów do końca ich okresu przechowywania. Administrator dostaje wtedy
  e-mail (na adres z Ustawienia → Ogólne) z prośbą o kontakt z operatorem usługi Minos,
  a w dzienniku błędów PHP serwera zostaje wpis (dziennik wtyczki znika razem z nią).
- **Usunięcie** wtyczki kasuje jej ustawienia (w tym klucz i sekret), dziennik, zadania
  i wszystkie dane `_minos_*` przy komentarzach. Komentarze zostają: opublikowana wersja
  zamaskowana pozostaje zamaskowana (oryginał znika razem z danymi wtyczki), a czekające —
  w moderacji. Czekające zgłoszenia błędnych werdyktów przepadają.

### Sieć witryn (multisite)

Każda witryna sieci ma własne ustawienia, klucz i zgodę, a przekazane teksty wycofuje tylko
klucz tej witryny.

- **Dezaktywacja dla całej sieci** wycofuje teksty w każdej jej witrynie, a **usunięcie**
  wtyczki — w każdej witrynie całej instalacji, zanim skasuje w nich dane. Zanim wyjdzie
  pierwsze zapytanie, żadna z tych witryn nie wysyła już tekstów.
- Witryny, które nie mają włączonej zgody ani zapisu o przekazanym tekście, przy dezaktywacji
  nie wysyłają nic. Przy usunięciu wysyłają wycofanie także one, jeśli mają ustawiony klucz:
  po pozostałych, w czasie, który został.
- Wszystkie te zapytania razem trwają **najwyżej 30 sekund** (jedno na witrynę, każde najwyżej
  10 sekund). Witryny, na które nie starczyło czasu albo których wycofania brama nie
  potwierdziła, wymienia jeden e-mail do administratora sieci (najwyżej 50 adresów i ich
  łączna liczba). Po dezaktywacji ich wycofania czekają na ponowną aktywację; po usunięciu nie
  ponowi ich nikt — poproś operatora usługi Minos o wycofanie zgłoszeń kluczy tych witryn.
- **W dużej sieci** albo gdy brama odpowiada wolno, 30 sekund nie wystarczy na wszystkie
  witryny. Zanim wtedy dezaktywujesz albo usuniesz wtyczkę, wyłącz zgodę w każdej witrynie
  i poczekaj na potwierdzenie: wycofania wysyła wtedy WP-Cron każdej z nich, bez tego limitu.
- Samo kasowanie danych limitu nie ma i obejmuje każdą witrynę. Jeśli przy tysiącach witryn
  serwer przerwie je z powodu czasu, usuń wtyczkę jeszcze raz (dokończy od miejsca, w którym
  przerwano) albo użyj WP-CLI, które limitu czasu nie ma.
- **Zanim usuniesz pojedynczą witrynę z sieci**, wyłącz w niej zgodę i poczekaj na
  potwierdzenie: razem z witryną znika jej klucz, a wtyczka nie wycofuje wtedy niczego.

## Dla programistów

Budowanie, testy i praca z atrapą bramy: [`docs/development.md`](docs/development.md).
Każda zmiana wtyczki przechodzi testy na prawdziwym WordPressie 6.0 (PHP 7.4) i najnowszym
(PHP 8.3) — zadanie „WordPress integration” w
[`.github/workflows/tests.yml`](.github/workflows/tests.yml) — z atrapą bramy w miejscu
usługi Minos.
