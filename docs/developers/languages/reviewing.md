# Reviewing a translation

You do not need to be a developer to help translate Idno. You need to read the language well. A **review sheet** is a spreadsheet with every sentence Idno shows: the English, the translation as it stands today, and an empty column where you write what should be better. You change what reads wrong, save the file and send it back.

Idno ships in nine languages besides English: Kiswahili, Español, Français, Deutsch, Nederlands, 日本語, 한국어, Bahasa Melayu and 简体中文. A computer program wrote the first version of each, and the site says so ("Machine translation, not yet checked by a native speaker") until a native speaker has read it. Your corrections are what takes that sentence away. Each part of this page says who it is for: [reviewing](#if-you-are-reviewing), [sending a sheet out and reading it back](#if-you-send-the-sheet), and [looking after a language](#if-you-maintain-the-language).

## If you are reviewing

### What you need

A computer with a spreadsheet program: LibreOffice Calc, Excel, or Google Sheets in a web browser. A phone is fine for reading the sheet, but not for sending corrections back, because it cannot save the file in the form Idno reads.

The sheet is a `.csv` file (a plain table of text). Open it, write in the **Your correction** column (and in **Comment**, if you like), leave **Row** and **English** as they are, and save it as CSV again.

A few sentences have a line break inside them, and every row has one when the sheet has a **Context** column. The sheet keeps each such sentence in one cell. Idno can read a line break inside a cell, but it cannot repair a sheet in which a program has split a cell into two rows, so after opening the file check that a sentence with a line break is still in one cell. LibreOffice Calc and Google Sheets, with the choices below, keep it whole; if you use Excel, follow its steps below and look at a few rows to see that they hold.

* **LibreOffice Calc:** open the file; when the import window appears, choose **Unicode (UTF-8)** and the separator **Comma**, and leave *Detect special numbers* unticked. To save, use *File*, *Save As*, file type **Text CSV**, and keep the format when asked.
* **Excel:** do not double-click the file. Use *Data*, *From Text/CSV*, choose **UTF-8** and **Comma**, set *Data Type Detection* to **Do not detect data types**, then *Load*. (Otherwise Excel would turn a cell like 3/4 into a date, and that row could not be read back.) To save, use *File*, *Save As*, **CSV UTF-8 (Comma delimited)**.
* **Google Sheets:** in a browser, use *File*, *Import*, *Upload*, pick the file, choose *Replace spreadsheet*, and untick *Convert text to numbers, dates, and formulas*. To save, use *File*, *Download*, **Comma-separated values (.csv)**.

If every row ends up in one long column, or letters look broken, close the file without saving and open it again with the choices above. A program that uses a semicolon instead of a comma is fine.

### The columns

| Column | What it is |
|---|---|
| **Row** | A short code (like `rc23f2d286f`) that tells Idno which sentence this is. Do not change it. |
| **Where it appears** | The part of Idno the sentence is in. The sheet is sorted by it, so sentences that belong together are together. |
| **English** | The English sentence. Do not change it. |
| **... now** | The translation as it stands today, under the language's own name (`Kiswahili now`). Empty means nobody has translated it yet. |
| **Your correction** | **This is the one to fill in.** |
| **Comment** | A note for the person who reads the sheet in: a doubt, a better idea. A person reads it; the software does not. |
| **Form** | For a sentence about a number ("1 comment", "5 comments"): which form this row is. It says `for one (1)` (in French `for one (1) or none (0)`, because French uses the same form for 0) or `for more than one`. A language that does not change a word for a number (Japanese, Korean, Chinese, Malay) has one row for the sentence, marked `for any number`. |
| **Notes** | What the parts like `%s` stand for, and what has to stay as it is. |
| **File** | Where developers find it. You can ignore it. |
| **Context** | (Only in some sheets.) The lines around the sentence, to help you see where it is used. |

### What to write

* The sheet has more than a thousand rows, and most are already translated. To find what needs a translation, filter the sheet on an empty **... now** column.
* If the translation is already good, **leave "Your correction" empty**. Only rows with something in that column are read.
* If it reads wrong, type the whole sentence the way it should be, not only the part that changes.
* Keep the parts Idno fills in, written `%s`, `%d` or like `%1$s`. They become a name, a number or an address. You may move them to where the sentence needs them.
* Keep anything between `<` and `>` (such as `<a href="%s">`) exactly as it is, and translate the words around it.
* A sentence about a number has a row for each form your language has. If you change one, check the others too.
* Idno is always written *Idno*; it is never translated.
* A few words stay in English in every language, such as Webmention, ActivityPub and the names of services. If the translation as it stands has them in English, leave them.
* If the right translation of a sentence really is the English word (a word your language borrows as it is), write it in your correction and say so in the **Comment** column. The person reading the sheet in then adds it to the list of words the language keeps; until they do, that row is not taken.
* You may sort the sheet, delete the rows you did not touch, or add a column of your own. Do not change **Row** or **English**, and do not change the first row (the column names).

If a program puts an apostrophe in front of a sentence that starts with `=`, `+`, `-` or `@`, leave it there: it is taken away when the sheet is read in.

### Making a translation read well

These are the things that most often make a machine translation (and a first human one) read oddly.

* **Read each sentence where it is used.** The **Where it appears** column says which part of the site it is in, and some sheets have a **Context** column. Better, open the site in your language next to the sheet. A button wants a verb ("Save"), a heading a noun, a sentence under a form an instruction. The English word "Post" is a noun for something you published and a verb for publishing it; the same word in your language may not be both.
* **One word for one thing.** Use the word the glossary gives (ask whoever sent you the sheet for the glossary: a small spreadsheet of Idno's recurring words, with a note on what each means and a column for each language). If "member" is `miembro` in one sentence of the Spanish, it is `miembro` in all of them, not `usuario` in the next.
* **The button that publishes and the label that says who can see a post must differ.** "Publish" (the button that puts a post online) and "Public" (who can see it, in the audience menu) are two things. French has *publier* and *public*, Spanish *publicar* and *Público*. Where one word would cover both in a language (Japanese 公開 and Korean 공개 can), choose another word for one of them, so a person does not wonder whether pressing the button shares the post with everyone.
* **Choose one way of addressing the reader and keep it** (*tu* or *vous*, *du* or *Sie*, the polite or the plain verb ending). The sentences already in the sheet show which one the site uses.
* **Count-neutral wording where your language has one form.** If your language does not change a word for a number (Japanese, Korean, Chinese, Malay), the sheet has a single row for "1 comment" and "5 comments", and the sentence must read right for 1 and for 100: a label that names the thing and then the number is safer than a sentence with an inflected noun. Where your language has two forms, write both rows. Where the English says "One star", the form for one item may leave the number out; but if that form is also used for 0 (French), keep the number.
* **A part that holds a name.** `%s` is often a person's name, a site's name or a web address, and the sentence cannot know how it ends. Do not put an ending, a case or a particle straight on it if your language would change the name; write the sentence so that the name stands alone, and do not assume its gender or number. In "%s liked this post" the name comes first and is followed by a verb that does not depend on it. The **Notes** column says what each `%s` stands for.
* **Punctuation belongs to the language.** A label that ends in a colon carries its colon in the string, so a French *Lieu :* has its space and a Japanese *場所：* its full-width mark. Quotation marks, ellipses and spacing follow your language's habit.

### Sending it back

Save the sheet as CSV (see above) and send the file to whoever sent it to you. They read it in and tell you which rows were not taken and why, for example because a `%s` or a tag was lost. Fix those rows and send the file again; the rows that were taken do not need to be sent twice.

## If you send the sheet

Send the `.csv` file with a link to this page, and ask for it back as a `.csv`. Keep a copy of what you sent.

When it comes back, read the **Comment** column yourself: it is not read in. After reading the sheet in (below), tell the reviewer which rows were not taken and why. A row is not taken when its English was changed, when the sentence no longer exists in Idno (the sheet came from an older version), or when its correction loses a `%s`, changes a tag or leaves a counted sentence half done.

## If you maintain the language

The commands read and write files in the Idno folder. They need no database, and they run even before the site is installed. Run them from the Idno folder (`composer console --` works instead of `php bin/console` on a checkout).

```bash
# Write the sheet of a language (every sentence of Idno and of its bundled plugins)
php bin/console idno:translations:sheet-export sw_KE sw_KE.csv

# Add the lines of code around each sentence, for the people translating it
php bin/console idno:translations:sheet-export sw_KE sw_KE.csv --context

# Read a returned sheet in
php bin/console idno:translations:sheet-import sw_KE sw_KE-returned.csv
```

A sheet for a language that has no catalogue yet is written with an empty "now" column, so a new language can start from one (see [Starting a new language](index.md#starting-a-new-language)). The sheet is UTF-8 with a byte order mark and every cell quoted, which is what Excel, LibreOffice and Google Sheets need to open it as it is.

* The export refuses to replace a file that is already there (it may hold someone's work); add `--force` to replace it.
* The import takes a correction only for a sentence Idno has, whose English is unchanged, and only if it passes the same checks as every translation (`idno:translations:check`). It never adds or changes an English sentence. It refuses a sheet that was made for another language, and a correction with a control character in it. It reads a file saved by any of the three programs (with or without the byte order mark, with CRLF or LF line ends, with a comma or a semicolon between the columns) and ignores columns it does not know.
* A row it does not take is listed with its row number in the sheet and the reason, and the command then exits with 1; the rows that passed are already written, so run it again with the fixes. When all went through it prints how many corrections were taken.
* A row whose correction equals the "now" column, for a sentence that was marked as a guess, approves that translation: it is no longer marked as a guess, and the site starts using it. For any other row it changes nothing.
* A sheet bigger than 8 MB, a workbook (`.xlsx`, `.ods`), a file that is not UTF-8 text, or one without the **Row**, **English** and **Your correction** columns is refused with a message.
* Reading a sheet in never says the language has been read by a native speaker. When the reviewers are done, run `idno:translations:check sw_KE --complete`, then `idno:translations:mark-reviewed sw_KE` (`--machine` undoes it).

### When a row is refused

The command prints one line for each row it does not take, such as:

```text
Rows 2 and 3 ("Idno needs a few things from this server before it can be set up. One needs ..."): not applied. The correction form 1 has the placeholders none where the source has %d (the same ones, in the same order, or numbered like %1$s).
0 corrections taken, 1 not taken (listed above).
```

A counted sentence (its row for one and its row for more than one) is taken together or not at all: the line names both rows, and when one form is wrong neither is written, even if the other was right. Fix the form named and send both rows again. Together they count as one in the summary.

| What it says | What happened | The fix |
|---|---|---|
| `has the placeholders ... where the source has ...` | A `%s`, `%d` or `%1$s` was lost, added or changed. | Put every placeholder back; number them (`%2$s ... %1$s`) to reorder. |
| `has a percent sign that is no placeholder` | A bare `%` in the text. | Write `%%` for a literal percent, and only where the English has one. |
| `has different HTML tags or attributes than the source` | A tag was lost or changed, or the text inside an attribute (`title="..."`) was translated. | Keep the tags exactly as in the English and translate only the words around them. |
| `has a < or > that is part of no tag of the source` or `has an HTML entity the source does not have` | A character that the markup treats as special. | Remove it, or write it as the English does. |
| `has other line breaks or other white space at its start or end` | A line break or space was added or lost. | Match the English's line breaks and edge spaces. |
| `is the English text unchanged (unless the string is in the allowed list)` | The correction is the English sentence. | If it is meant, add the exact English sentence on a line of its own to `languages/checks/same-as-english.<locale>.txt` (or `same-as-english.txt` for every language) and import again. |
| `has N forms but the language has M`, `form N is empty` | A counted sentence left half done. | Fill in every form the language has. |
| `the row has no number in its "Row" column` or `its "Row" number belongs to more than one string` | The **Row** cell was emptied or altered. | Put it back as exported, or export a fresh sheet. |
| `the correction is far too long` | Far more text than any sentence has, often a pasted page. | Write only the sentence. |
| `has %% where the source has no percent sign` | A percent sign (written `%%`) in a sentence whose English has none. | Remove it. |
| `the site has no such string` | The English changed since the sheet was made, or the **Row** cell was altered. | Export a fresh sheet and copy the correction across. |
| `the English in this row is not the English of the site` | The **English** column was edited. | Put it back as exported. |
| `the sheet has this row twice` | Two rows with the same code. | Delete one; the first is the one used. |
| `the correction holds a character that cannot be seen or typed` | A control or text-direction character, often pasted from a chat or a web page. | Retype the sentence. |
| `This does not look like the review sheet` or a message about a workbook | The file is not the CSV (an `.xlsx` or `.ods` was sent, or the column names were changed). | Save the sheet as CSV again and keep the first row as it was. |
| `This sheet is for ..., and you are reading it into ...` | The sheet's "now" column names another language. | Use the sheet of the language you read it into. |

The command lists at most 50 refusals and then says `and N more rows were not taken (the list is cut here)`. Fix those, import again, and the rest are listed.

### The lists and the glossary

Two files in `languages/` keep a language honest:

* `languages/checks/same-as-english.txt` lists the exact English sentences that every language keeps as they are (Webmention, ActivityPub, the names of services). `languages/checks/same-as-english.<locale>.txt` lists the ones a single language writes as English does. One sentence to a line, written exactly as in the English; lines beginning with `#` are notes. A translation that is the English text unchanged is refused unless it is on a list.
* `languages/glossary.csv` is the translators' glossary: a row for each recurring term with a note on its meaning in Idno and a column for each language. It is for people; no command reads it. Send it with a sheet, and when a reviewer settles a word, add it.
