# Import/Export Specification

Goal: give every module the same way to take a customer's CSV or Excel file in
and to give their data back, so an organization can start from its existing
files and can leave with its data. The infrastructure is generic; the business
rules stay in the module that owns the data.

Date: 2026-12-22

## 1. Decisions

- **Generic infrastructure, local business logic.** The `import-export` module
  knows files, mapping, jobs, progress and reports. It never knows what a
  customer is. A module offers a dataset by registering an importer, an
  exporter, or both.
- **DuckDB is the only file engine.** Its official command-line program runs in
  a separate process, pinned by version and checksum in the Docker image. No
  driver interface, no second engine, no Composer package.
- **PostgreSQL is the only source of truth.** What DuckDB holds is derived from
  the uploaded file and can be rebuilt at any time.
- **Nothing is written before the user has seen the result of a check.** A
  check runs the whole import without writing: how many records would be
  created, updated, left alone, rejected and why, and what the first rows would
  write.
- **Partial import by default.** Good rows go in, bad rows are rejected with
  their reasons and come back in a file to correct and import again.
- **The file bends to nobody's template.** The user keeps their columns, their
  order and their words: they join two columns, say what a word means, give a
  value for empty cells. The next file with the same columns is already mapped.
- **The user chooses what recognizes a record**: for customers their code, their
  phone or their identification number, never their name. Without any of them,
  every row creates a customer, who receives a code.
- **A column no field matches is ignored**, a zone or a salesperson for
  instance. The day the software gains such a field, the user imports the file
  again and the recognized records receive it.
- **A missing reference is rejected, never created.** An import of customers
  does not invent a price level.
- **An empty cell never erases.** On an update it leaves the stored value as it
  is.
- **Writes go through the services of the owning module**, so an import obeys
  the same rules as the API.
- **Imported and exported files stay out of Library.** Whoever may browse
  Library would otherwise read a customer list they have no permission on, and
  its quota and trash do not suit temporary files.
- **An import writes nothing its check did not announce.** When someone changed
  the data in between, the row is given back and their change stays.
- First dataset: customers, import and export. Products, then opening stock,
  are separate slices.

## 2. Who does what

| The `import-export` module | The module that owns the data |
| --- | --- |
| Receives, stores, reads and writes files | Declares the fields, their type, the ones a creation requires |
| Reads the columns and suggests a mapping | Names the fields a record may be recognized by |
| Converts cells to typed values | Gives the validation rules of a row |
| Finds keys repeated in the file, remembers how the last one was read | Finds existing records and references, in bulk |
| Runs check and import by chunks, resumes them | Creates and updates through its own services |
| Counts, keeps rejections, builds the reject file | Gives the query and the columns of an export |
| Checks permissions, tenancy, limits, retention | |

`import-export` depends on `shared`, `organization` and `iam` only. Business
modules depend on it, never the reverse.

## 3. What a module implements

Registered in the module's provider, by the key the API uses:

```php
public function boot(DatasetRegistry $datasets): void
{
    $datasets->registerImporter('customers', CustomerImporter::class);
    $datasets->registerExporter('customers', CustomerExporter::class);
}
```

`ImporterInterface`, one instance per job run:

| Method | Role |
| --- | --- |
| `definition()` | Label, model, fields, and those a record may be recognized by, the surest first. |
| `prepare(rows, context)` | Called once per chunk before any row is read, and again if two of its rows reach the same record: loads existing records and references in bulk. Never one query per row. When the context writes, it locks the records. |
| `matches(row)` | The existing records of a row, from what `prepare` loaded. Several mean the row is rejected. |
| `rules(row, existing)` | Laravel rules of the row's values. |
| `create(row)` | Creates through the module's service. |
| `changes(existing, row)` | The fields the row would write, with the value each one replaces. None means the record stays as it is. The preview shows them. |
| `update(existing, row)` | Updates through the module's service. |

`ExporterInterface`: `definition()` (label, model, columns),
`filterRules()`, `query(filters)` (scoped to the organization, relations eager
loaded) and `row(model)`.

An additive operation, such as a stock movement, has no natural key: repeating
it would count twice. Such a dataset must only be recognized by a stable
external event id. None exists yet.

## 4. Course of an import

```text
upload ─► draft ─► checking ─► checked ─► importing ─► completed
            ▲          │          │           │    └──► completed_with_errors
            └── layout ┴──────────┘           └───────► failed ─► resume
```

| Gesture | From | To |
| --- | --- | --- |
| Upload | — | `draft` |
| Change the layout (sheet, header row, delimiter) | `draft`, `checked`, `failed` never confirmed | `draft` |
| Check (mapping, recognition, mode, date order) | `draft`, `checked`, `failed` never confirmed | `checking` |
| Confirm | `checked` with something to import | `importing` |
| Resume | `failed` once confirmed | `importing` |
| Cancel | `draft`, `checking`, `checked`, `importing`, `failed` | `cancelled` |

`checked`, `completed`, `completed_with_errors` and `failed` are reached by the
jobs. Cancelling while importing stops after the current chunk; what is already
written stays written.

1. **Upload and inspection**, in the request. The format comes from the
   content, not the extension. The first rows are read to list the sheets,
   propose a header row, name the columns and keep a 20-row preview. An
   unreadable file is refused and nothing is kept.
2. **Mapping**, section 5. A suggestion is ready before the user starts.
3. **Check**, queued. Same code as the import, without the writes. It keeps a
   **preview of the result**: the first 50 rows to create and the first 50 to
   update, with the record each one updates and every value before and after.
   This is where a user sees a wrong mapping, or a customer they already have
   about to be created. It also keeps a fingerprint of every change of every
   row: the record, the field, the value replaced and the value written.
4. **Confirmation.** An explicit gesture; a second click finds the import no
   longer `checked` and is refused. The counters, rejections and preview of the
   check are cleared: the import counts what it really does.
5. **Import**, queued. Every row is identified and validated again, since the
   data may have changed since the check, days ago perhaps. A row that would now
   write a change the check did not announce is rejected.
6. **Report.** Total, created, updated, unchanged, skipped, rejected, and the
   reject file.

## 5. Mapping

Each field takes:

- **columns**: one, or up to five joined by a space for a text or a phone
  ("Nom" and "Prénom" make the name). One column may serve several fields;
- **a value**, for the rows whose cells are empty, or for every row when the
  file has no such column (country = Bénin). It completes the records the import
  creates and never changes one that existed, unless the mode is `update`:
  with nothing to create, it can only be meant for them (is active = no, for a
  list of customers to close). A field that tells rows apart takes none;
- **words**, for a yes/no field: which texts of the file mean yes, which mean
  no. They come before the words the field knows, which come before the usual
  ones. The user picks them from the list of the texts the column holds, with
  their number of rows, instead of discovering them one rejected row at a time.

A field left out is not touched. Some fields need others: an address cannot be
created without its city and country, so the check asks for them at once rather
than rejecting every row.

**Recognition.** The user picks the field that tells which record a row is
about, among those of the dataset, or none. With none, the only mode is
`create`: importing the same file twice creates everything twice.

**Phones** are compared by their digits: `+229 97 00 00 01` and
`229-97-00-00-01` are the same number. Nothing more is guessed: `97000001`,
without its country code, is another one. The preview shows who would be created
because of it.

**Suggestion.** The choices of the organization's last confirmed import of the
dataset whose columns are all in the new file, found by header wherever they
moved. Nothing more is stored for it. Otherwise headers are compared with the
field's name, label and other known names, ignoring case, accents and
punctuation. If the earlier import recognized nobody although the file holds a
phone, the suggestion recognizes by the phone: the customers now exist.

## 6. Life of a row

For each chunk: read the raw text, convert, identify, resolve, validate,
classify, write.

| Situation | Result |
| --- | --- |
| Key empty | Rejected |
| Key present on several rows of the file, or another value two records cannot share | All of them rejected: nothing tells which one is right |
| Several records have the key | Rejected, or skipped in mode `create` |
| No recognition chosen | Created |
| Key unknown, mode `create` or `create_or_update` | Created |
| Key unknown, mode `update` | Rejected |
| Key known, mode `create` | Skipped |
| Key known, mode `update` or `create_or_update` | Updated, or unchanged when every value is the same |
| A value cannot be converted or breaks a rule | Rejected, with every reason found |
| A reference is unknown or matches several records | Rejected |
| The owning service refuses the write | Rejected with its message; the other rows go on |

### When the data changed after the check

The import compares what each row would write now with what its check announced,
change by change:

| Meanwhile, someone | The row |
| --- | --- |
| Changed a field the row writes, or announced as already the same | Rejected; their value stays |
| Changed a field the row does not give | Written |
| Already made some of the changes of the row | The others are written |
| Deleted the record | Rejected, not created again |
| Created a record with the same key | Rejected; their record stays |
| Added the price level the row was rejected for | Still rejected: its write was never announced |

The reason says the data changed, and the row comes back in the reject file: to
import it again shows what it would do now. Records are locked as they are read
to be written, so a change made while the import runs is seen as well.
PostgreSQL unique constraints remain the last barrier against a record created
at that very moment.

### Conversions

Cells reach the module as text; nothing is guessed at reading.

- Text: cleaned as the API cleans its own (`Str::sanitize`): invisible
  characters around it dropped, inner spaces collapsed. A number in scientific
  notation (`3.2019E+12`) is rejected: Excel has already lost digits.
- A cell showing a failed formula (`#N/A`, `#REF!`, `#VALEUR!`) is rejected in
  every field, so it never replaces a good value.
- Phone: any text with at least six digits. To recognize a record by it, a cell
  must hold one number only, 15 digits at most.
- Yes/no: the words of the user, those of the field, then `1`, `0`, `true`,
  `false`, `yes`, `no`, `y`, `n`, `x`, `oui`, `non`, `o`, `vrai`, `faux`.
- Date: `YYYY-MM-DD` always; `03/04/2026` by the date order chosen with the
  mapping (`dmy` by default, or `mdy`); an Excel day number in an Excel file,
  counted from 1904 when the workbook says so (old Excel for Mac).
- A leading `'` before `=`, `+`, `-`, `@` is removed: our own CSV files add it
  (section 9).

Amounts and quantities come with the first dataset that needs them.

## 7. Reading files with DuckDB

Checked on DuckDB 2.0.1 LTS in the project image; the defaults are not safe:

- `read_xlsx` stops at the first blank row and drops cells to the right of the
  first row's last cell. Every read passes an explicit range up to the last
  Excel row, `stop_at_empty = false`, `header = false` and
  `all_varchar = true`. The row number then is the Excel row number, which is
  what the report shows.
- Its CSV detection picks the wrong delimiter on ordinary files, and takes rows
  starting with `#` for comments: it drops them without a word. Detection is
  off. The module finds the delimiter on the first rows (the user can change
  it), then rewrites the file with one kind of line end and tells DuckDB every
  option, the number of columns included.
- Files that are not UTF-8 are converted first: UTF-16 by its mark, otherwise
  Windows-1252.
- Rows are staged as `(row number, list of cells)`. Columns are addressed by
  position, so a header chosen by the user never enters SQL.
- Dates arrive as day numbers and yes/no as `1`/`0`: conversions handle it.
- CSV rows are numbered by record, as a spreadsheet shows them: a blank line
  counts, and a quoted cell may span lines. A quote that is never closed makes
  the file unreadable rather than swallowing the rows after it.

Each call starts a short-lived process limited in memory, threads and time,
with an empty environment. It may only read and write the directory of the
import being processed; its configuration is locked before a user file is
opened. An Excel file is refused when its uncompressed size exceeds the limit.
Staging stops at the same limit for the text of all cells, since a small
workbook may repeat one long text, and one row past the row limit.

| Limit | Default |
| --- | --- |
| File size | 25 MB |
| Uncompressed Excel content, text of all cells | 500 MB |
| Rows | 100,000 |
| Columns | 100 |

Measured at 100,000 rows: staging takes about 0.6 s, 3.3 s with 100 columns.
Measured on customers recognized by phone among 20,000: 1 ms a row to check,
8 ms a row to create with a phone, an email and an address, so about a quarter
of an hour for the largest file.

## 8. Jobs, resuming and tenancy

- Jobs run on their own queue, `bulk`, with its own Horizon supervisor, so an
  import never delays an email.
- A job works about 40 seconds, then queues its continuation. It stays under
  the worker timeout, survives a deployment, and a large file does not keep
  a small one waiting.
- Each chunk of 200 rows is one PostgreSQL transaction holding the domain
  writes, the rejections, the counters and the position reached. A crash
  replays from that position: no row is written twice and none is lost. The
  import row is locked meanwhile, so two workers never process the same chunk.
- Each row is written in its own savepoint; one refusal does not undo the
  others.
- Staging lives in a local directory of the worker. If it is gone, or another
  machine continues, it is rebuilt from the uploaded file. It is deleted when
  the run ends or is found cancelled; each machine also sweeps what it left
  behind for more than a day before it stages another file.
- An hourly command fails the runs that settled nothing for two hours: their
  job was lost with its queue. The import can then be resumed.
- A job acts as the member role that confirmed it. That role is loaded and
  checked at every run: a role withdrawn meanwhile stops the import, which
  becomes `failed`.

## 9. Exports

- The user picks a dataset, columns, filters and `xlsx` or `csv`. The export is
  queued, then downloaded.
- PHP reads the owning module's query by pages and writes the rows; DuckDB
  turns them into an Excel file with real dates and yes/no cells. DuckDB never
  connects to PostgreSQL.
- Columns have the same names as the import fields, so an exported file can be
  imported back with its suggested mapping.
- CSV files are UTF-8 with a byte order mark, separated by `;` so that Excel
  opens them directly in French; `,` can be asked for. A text starting with
  `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading `'`: a cell must
  not become a formula in the reader's spreadsheet.
- An export that fails starts again from the beginning: it only reads.

## 10. Data

| Table | Content |
| --- | --- |
| `import_export_imports` | One import: dataset, file, layout, columns, previews of the file and of the result, mapping, recognition, mode, status, position, counters, failure, who created, confirmed and cancelled it. |
| `import_export_rejections` | One rejected row: its number in the file and its errors by field. |
| `import_export_expected_writes` | One row the check announced as created or updated: its number in the file and the fingerprints of its changes, never the values. Deleted when the import is over, or by a new check. |
| `import_export_exports` | One export: dataset, format, columns, filters, status, row count, file, who asked for it. |

Files are private, under `organizations/{organization}/import-export/` on the
configured disk. A daily command deletes the files, previews, rejections and
expected writes of an import 30 days after its last change, and the file of an export after 7
days. The row with its counters stays as history; an import still waiting for a
gesture (`draft`, `checked`, `failed`) becomes `cancelled`, since its file is
gone.

## 11. API and permissions

Under `/v1/import-export`:

| Route | Purpose |
| --- | --- |
| `GET datasets` | Datasets the member may import or export, with their fields and columns |
| `GET`, `POST imports`; `GET imports/{import}` | List, upload, follow |
| `PUT imports/{import}/layout` | Read the file again with another sheet, header row or delimiter |
| `GET imports/{import}/suggestion` | How to read the file, section 5 |
| `GET imports/{import}/words` | The different texts of a column, for a yes/no field |
| `POST imports/{import}/check`, `confirm`, `resume`, `cancel` | Gestures of section 4 |
| `GET imports/{import}/rejections` | Rejected rows with their errors |
| `GET imports/{import}/rejections/file` | Reject file, in the format of the uploaded file |
| `GET`, `POST exports`; `GET exports/{export}`, `GET exports/{export}/file` | Ask for, follow and download an export |

Two permissions are always needed: one on this module and one on the data.

| Gesture | This module | The dataset's model |
| --- | --- | --- |
| Read an import | `import_export_import.view` | `view` |
| Upload, suggestion, words, check, confirm, resume, cancel | `import_export_import.create` | `create`, `update` or both, by mode |
| Read or download an export | `import_export_export.view` | `view` |
| Ask for an export | `import_export_export.create` | `view` |

They are checked in the request and again by the job.

## 12. Customers

New column `customer_customers.reference`: optional, 50 characters at most,
unique in the organization among customers not deleted, ignoring case. It is
readable and writable in the API.

| Field | Type | Notes |
| --- | --- | --- |
| `reference` | Text | Recognizes. Unique. A customer created without one receives the next free `CLI-000001`. |
| `name` | Text | Required to create. |
| `is_company` | Yes/no | Required to create. Also understands entreprise, société, particulier… |
| `identification_number` | Text | Recognizes. Required for a company. |
| `phone` | Phone | Recognizes, by any phone of the customer. |
| `email` | Text | |
| `address_line`, `city`, `country` | Text | The three are needed for a first address. |
| `is_active` | Yes/no | A new customer is active by default. |
| `price_level` | Text | Name of an existing price level. |
| `price_level_currency` | Text | Needed only when several levels have that name; rejected without a price level. |
| `payment_due_date` | Date | Today or later when it changes. |

- **One phone, one email, one address per row: the main ones.** On an update,
  a new value replaces the main one; the others stay as they are. A phone or an
  email the customer already has changes nothing.
- **An address is taken only from the file.** A city or a country chosen for
  every row completes the first address of a customer; alone, it creates none.
- Two rows may reach the same customer through two of its phones. The check
  compares both with the stored customer. The import writes the first; the second
  is written too when they agree, and rejected when it would undo the first.
- A code held by another customer is refused, even when a row above gives that
  customer a new one: import the rejected row again.
- The field that recognizes a customer is never rewritten; the others are, the
  code included.
- The built-in walk-in customer is neither exported nor updated by an import.
- An export has the same columns, so the file can be corrected and imported
  back. A customer without a reference is exported with an empty one: recognize
  by phone, or give a reference.
- A cell with two phones is stored as it is, as one contact.

## 13. Later

- Products, then opening stock.
- Exports with the user's own titles and words, saved under a name.
- Several phones, emails or addresses per row.
- An option to erase with empty cells.
- Empty template to download; Parquet exports.
- Writing by lots for datasets where one service call per row is too slow.
- Whether imports and exports are features of a billing plan.
