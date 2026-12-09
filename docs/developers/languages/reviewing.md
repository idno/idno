# Reviewing a translation

You do not need to be a developer to help translate Idno. You need to read the language well. A **review sheet** is a spreadsheet with every sentence Idno shows: the English, the translation as it stands today, and an empty column where you write what should be better. You change what reads wrong, save the file and send it back.

## If you are reviewing

### What you need

A computer with a spreadsheet program: LibreOffice Calc, Excel, or Google Sheets in a web browser. A phone is fine for reading the sheet, but not for sending corrections back, because it cannot save the file in the form Idno reads.

The sheet is a `.csv` file (a plain table of text). Open it, change only the **Your correction** column, and save it as CSV again.

* **LibreOffice Calc:** open the file; when the import window appears, choose **Unicode (UTF-8)** and the separator **Comma**, and leave *Detect special numbers* unticked. To save, use *File*, *Save As*, file type **Text CSV**, and keep the format when asked.
* **Excel:** do not double-click the file. Use *Data*, *From Text/CSV*, choose **UTF-8** and **Comma**, set *Data Type Detection* to **Do not detect data types**, then *Load*. (Otherwise Excel would turn a cell like 3/4 into a date, and that row could not be read back.) To save, use *File*, *Save As*, **CSV UTF-8 (Comma delimited)**.
* **Google Sheets:** in a browser, use *File*, *Import*, *Upload*, pick the file, choose *Replace spreadsheet*, and untick *Convert text to numbers, dates, and formulas*. To save, use *File*, *Download*, **Comma-separated values (.csv)**.

If every row ends up in one long column, or letters look broken, close the file without saving and open it again with the choices above. A program that uses a semicolon instead of a comma is fine.

### The columns

| Column | What it is |
|---|---|
| **Row** | A short code (like `r09f7bc7d64`) that tells Idno which sentence this is. Do not change it. |
| **Where it appears** | The part of Idno the sentence is in. The sheet is sorted by it, so sentences that belong together are together. |
| **English** | The English sentence. Do not change it. |
| **... now** | The translation as it stands today. Empty means nobody has translated it yet. |
| **Your correction** | **This is the one to fill in.** |
| **Comment** | A note for the person who reads the sheet in: a doubt, a better idea. A person reads it; the software does not. |
| **Form** | For a sentence about a number ("1 comment", "5 comments"): which form this row is. |
| **Notes** | What the parts like `%s` stand for, and what has to stay as it is. |
| **File** | Where developers find it. You can ignore it. |
| **Context** | (Only in some sheets.) The lines around the sentence, to help you see where it is used. |

### What to write

* If the translation is already good, **leave "Your correction" empty**. Only rows with something in that column are read.
* If it reads wrong, type the whole sentence the way it should be, not only the part that changes.
* Keep the parts Idno fills in, written `%s`, `%d` or like `%1$s`. They become a name, a number or an address. You may move them to where the sentence needs them.
* Keep anything between `<` and `>` (such as `<a href="%s">`) exactly as it is, and translate the words around it.
* A sentence about a number has a row for each form your language has. If you change one, check the others too.
* Idno is always written *Idno*; it is never translated.
* You may sort the sheet, delete the rows you did not touch, or add a column of your own. Do not change **Row** or **English**, and do not change the first row (the column names).

If a program puts an apostrophe in front of a sentence that starts with `=`, `+`, `-` or `@`, leave it there: it is taken away when the sheet is read in.

### Sending it back

Save the sheet as CSV (see above) and send the file to whoever sent it to you. They read it in and tell you which rows were not taken and why, for example because a `%s` or a tag was lost. Fix those rows and send the file again; the rows that were taken do not need to be sent twice.

## If you send the sheet

Send the `.csv` file with a link to this page, and ask for it back as a `.csv`. Keep a copy of what you sent.

When it comes back, read the **Comment** column yourself: it is not read in. After reading the sheet in (below), tell the reviewer which rows were not taken and why. A row is not taken when its English was changed, when the sentence no longer exists in Idno (the sheet came from an older version), or when its correction loses a `%s`, changes a tag or leaves a counted sentence half done.

## If you maintain the language

The commands read and write files in the Idno folder. They need no database, and they run even before the site is installed.

```bash
# Write the sheet of a language (every sentence of Idno and of its bundled plugins)
php bin/console idno:translations:sheet-export sw_KE sw_KE.csv

# Add the lines of code around each sentence, for the people translating it
php bin/console idno:translations:sheet-export sw_KE sw_KE.csv --context

# Read a returned sheet in
php bin/console idno:translations:sheet-import sw_KE sw_KE-returned.csv
```

* The export refuses to replace a file that is already there (it may hold someone's work); add `--force` to replace it. A language with no catalogue yet exports with an empty "now" column.
* The import takes a correction only for a sentence Idno has, whose English is unchanged, and only if it passes the same checks as every translation (`idno:translations:check`). It never adds or changes an English sentence. It refuses a sheet that was made for another language, and a correction with a control character in it. A row it does not take is listed with its row number in the sheet and the reason, and the command then exits with 1; the rows that passed are already written, so run it again after the fixes.
* A row whose correction equals the "now" column, for a sentence that was marked as a guess, approves that translation: it is no longer marked as a guess, and the site starts using it. For any other row it changes nothing.
* A sheet bigger than 8 MB, a workbook (`.xlsx`, `.ods`), a file that is not UTF-8 text, or one without the **Row**, **English** and **Your correction** columns is refused with a message.
* Reading a sheet in never says the language has been read by a native speaker. When the reviewers are done, run `idno:translations:check sw_KE`, then `idno:translations:mark-reviewed sw_KE`.
