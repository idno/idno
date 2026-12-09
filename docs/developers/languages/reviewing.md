# Reviewing a translation

You do not need to be a developer to help translate Idno. You only need to read the language well. A **review sheet** is a spreadsheet with every sentence Idno shows, the English next to the translation as it stands today, and an empty column where you write what should be better. You change what reads wrong, save the file and send it back. This page is for the people who review a language, for whoever sends them the sheet, and for the maintainer who reads it back in.

## If you are reviewing

### Opening the sheet

The sheet is a `.csv` file (a plain table). Open it in whatever you have. Two things matter: the text is **UTF-8**, and the columns are separated by a **comma**.

* **Excel:** do not double-click the file. Choose *Data*, *From Text/CSV*, pick the file, set *File origin* to **65001: Unicode (UTF-8)** and *Delimiter* to **Comma**, then *Load*. (On a phone or tablet, open it with Google Sheets instead.)
* **LibreOffice Calc:** open the file. In the window that appears, set *Character set* to **Unicode (UTF-8)**, *Separated by* to **Comma**, and leave *Detect special numbers* off.
* **Google Sheets:** *File*, *Import*, *Upload*, then set *Separator type* to **Comma** and untick *Convert text to numbers, dates, and formulas*.

If every row ends up in one long column, or accents and letters look broken, the file was opened with the wrong choices: close it without saving and open it again.

### What each column is

| Column | What it is |
|---|---|
| **Row** | A number that tells Idno which sentence this is. Leave it alone. |
| **Where it appears** | The part of Idno the sentence belongs to. The sheet is sorted by it, so the sentences you read together belong together. |
| **English** | The sentence in English. Leave it alone. |
| **... now** | The translation as it stands today. Empty means nobody has translated it yet. |
| **Your correction** | **This is the one to fill in.** |
| **Comment** | Anything you want to tell us: a doubt, a better idea, a word you could not place. |
| **Form** | For a sentence about a number ("1 comment", "5 comments"): which one this row is. |
| **Notes** | What the parts like `%s` stand for, and what has to stay as it is. |
| **File** | Where the developers find it. You can ignore it. |
| **Context** | (Only in some sheets.) The lines of the page around the sentence, to help you see where it is used. |

### What to write

* If the translation is already good, **leave "Your correction" empty**. Only rows with something in that column are read.
* If it reads wrong, type the whole sentence the way it should be, not only the part that changes.
* Keep the parts that Idno fills in, written `%s`, `%d` or like `%1$s`. They become a name, a number or an address. You may move them to where the sentence needs them.
* Keep anything between `<` and `>` (such as `<a href="%s">`) exactly as it is, and translate the words around and between the tags.
* A sentence about a number has two rows, one for "one" and one for "more than one". Fill in both.
* Idno is always written *Idno*; it is never translated.
* You can sort the sheet, delete the rows you did not touch, or add a column of your own. Do not change **Row** or **English**: a row whose English was changed is not read.

If a program puts an apostrophe in front of a sentence that starts with `=`, `+`, `-` or `@`, leave it there: Idno takes it away.

### Saving and sending it back

Save it as a **CSV with UTF-8**, and keep the comma.

* **Excel:** *File*, *Save As*, and choose **CSV UTF-8 (Comma delimited)**.
* **LibreOffice Calc:** *File*, *Save As*, file type **Text CSV**, tick *Edit filter settings*, and choose **Unicode (UTF-8)**, separator **,** and quote **"**.
* **Google Sheets:** *File*, *Download*, **Comma-separated values (.csv)**.

Send the file back to whoever sent it to you. Your corrections are checked when they are read in: if one of them loses a `%s` or a tag, that row is returned to you with the reason, and every other row is still taken.

## If you send the sheet

Send the `.csv` file with the instructions above (or a link to this page). Ask for it back as a `.csv` too, and keep a copy of what you sent: the **Row** numbers in a returned sheet are matched to the strings Idno has when it is read in, so a sheet from a much older copy of Idno may have rows that no longer exist (they are reported and skipped).

## If you maintain the language

Both commands read and write files only; they do not need a running site.

```bash
# Write the sheet of a language (every string of Idno and of the bundled plugins)
php bin/console idno:translations:sheet-export sw_KE sw_KE.csv

# Add the lines of code around each sentence, for the people translating it
php bin/console idno:translations:sheet-export sw_KE sw_KE.csv --context

# Read a returned sheet back in
php bin/console idno:translations:sheet-import sw_KE sw_KE-returned.csv
```

* The export refuses to replace a file that is already there (it may hold someone's work); add `--force` to replace it. A language that has no catalogue yet exports with an empty "now" column.
* The import takes a correction only for a sentence the catalogue already has and whose English is unchanged. It never adds or changes an English sentence. A correction goes through the same checks as every catalogue (`idno:translations:check`): the placeholders and tags must match the English, and a sentence with a number needs all its forms. Every row it does not take is printed with its row number in the sheet and the reason, and the command then exits with 1; the rows that passed are written.
* A sheet bigger than 8 MB, a file that is not UTF-8 text, or one without the **Row**, **English** and **Your correction** columns is refused with a message.
* Importing never says that the language has been read by a native speaker. When the reviewers are done, run `idno:translations:check sw_KE`, then `idno:translations:mark-reviewed sw_KE`.
