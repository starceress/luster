<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Manages additional (custom) field definitions for a single listing. Lets the
 admin add, edit, and delete extra member fields like "Favourite character" or
 "Favourite episode". Adding a field creates the database column via ALTER TABLE;
 deleting one drops the column. Field metadata (label, type, required) is stored
 in the listing registry table and read dynamically by FieldRepo.
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use InvalidArgumentException;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Core\Validator;
use Luster\Models\AdditionalField;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\FieldRepo;
use Luster\Support\ExpectedFailure;
use Luster\Support\LegacyFieldTemplateScanner;

/**
 * Manages custom additional-field definitions for a single listing.
 *
 * Adding a field issues an ALTER TABLE on the member table; deleting one
 * drops the column. Field metadata (name, label, type, required, options) is
 * stored in the listing registry row and loaded dynamically by FieldRepo.
 */
final class FieldController extends AdminController
{
    // -----------------------------------------------------------------------
    // GET /admin/listings/{fid}/fields
    // -----------------------------------------------------------------------

    /**
     * Lists all custom fields defined for the given listing.
     */
    public function index(Request $req, array $params): Response
    {
        $listingId = (int) ($params['fid'] ?? 0);

        [$listing, $fieldRepo] = $this->resolve($listingId);

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $fields  = $fieldRepo->getFieldsForListing($listingId);
        $success = (string) $req->query('success', '');
        $error   = (string) $req->query('error', '');

        return $this->adminLayout('admin/listings/fields/index.php', 'Fields', 'listings', [
            'listing' => $listing,
            'fields'     => $fields,
            'unsavable_fields' => $fieldRepo->fieldsWithoutColumn($listing->dbprefix, $fields),
            'success'    => $success,
            'error'      => $error,
        ], '', [
            $this->crumb('Owned Listings', $this->adminUrl('/admin/listings')),
            $this->crumb($listing->subject, $this->adminUrl('/admin/listings/' . $listing->id . '/edit')),
        ]);
    }

    // -----------------------------------------------------------------------
    // POST /admin/listings/{fid}/fields/add
    // -----------------------------------------------------------------------

    /**
     * Validates the new field definition, adds the column via ALTER TABLE,
     * and saves the updated field list to the listing registry.
     */
    public function add(Request $req, array $params): Response
    {
        $listingId = (int) ($params['fid'] ?? 0);
        $fromEdit     = $req->post('from_edit', '') === '1';

        if (!$req->isPost()) {
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', 'Invalid request method.');
        }

        [$listing, $fieldRepo] = $this->resolve($listingId);

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $name     = trim((string) $req->post('name', ''));
        $label    = trim((string) $req->post('label', ''));
        $type     = trim((string) $req->post('type', 'text'));
        $required = (string) $req->post('required', '0');
        $options  = trim((string) $req->post('options', ''));

        $v = new Validator([
            'name'     => $name,
            'label'    => $label,
            'type'     => $type,
            'required' => $required,
        ]);

        $v->field('name')->required()->maxLength(30);

        // Pattern validated separately — Validator has no alphanumeric_underscore rule
        if ($name !== '' && !preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            $v->addFieldError('name', 'The name field may only contain letters, numbers, and underscores.');
        }

        // A built-in column's name, a {fan_...} template token's name, or the
        // additional_ prefix that a field's column can have.
        if (AdditionalField::isReservedName($name)) {
            $v->addFieldError('name', "'{$name}' is a reserved name and can't be used for a field.");
        }

        $v->field('label')->required()->maxLength(100);
        $v->field('type')->required()->in(['text', 'dropdown', 'checkbox', 'radio']);
        $v->field('required')->in(['0', '1']);

        if ($v->fails()) {
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', implode(' ', $v->allErrors()));
        }

        $existingFields = $fieldRepo->getFieldsForListing($listingId);

        // MySQL column names ignore case, so "Fave" and "fave" would be one column.
        foreach ($existingFields as $f) {
            if (strcasecmp($f->name, $name) === 0) {
                return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', "A field named '{$f->name}' already exists.");
            }
        }

        // Build serializable array from existing AdditionalField objects
        $fieldsArray = $this->toArray($existingFields);
        $fieldsArray[] = [
            'name'     => $name,
            'label'    => $label,
            'type'     => $type,
            'required' => $required === '1',
            'options'  => $options,
        ];

        try {
            // Add the DB column first; if it fails, the definition is not saved
            $fieldRepo->addColumn($listing->dbprefix, $name, $options);
        } catch (InvalidArgumentException $e) {
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', $e->getMessage());
        } catch (\PDOException $e) {
            // Only MySQL/MariaDB's duplicate-column error means "a column is
            // already there"; anything else isn't guessed at.
            $info = $e->errorInfo;
            if (is_array($info) && ($info[0] ?? null) === '42S21' && (int) ($info[1] ?? 0) === 1060) {
                return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', "This listing's member table already has a column for a field called '{$name}'. Try another name.");
            }
            error_log("[Luster] Add Field: adding '{$name}' to listing #{$listingId} failed: " . $e->getMessage());
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', "Couldn't add this field because of a database error. Nothing was changed.");
        }

        $fieldRepo->saveFields($listingId, $fieldsArray);

        return $this->redirectAfterFieldAction($listingId, $fromEdit, 'success', 'Field added successfully.');
    }

    // -----------------------------------------------------------------------
    // GET + POST /admin/listings/{fid}/fields/edit
    // -----------------------------------------------------------------------

    /**
     * Renders the edit form (GET) or saves updated label/type/required/options
     * back to the listing registry row (POST). The DB column itself is not
     * renamed; only the metadata changes.
     */
    public function edit(Request $req, array $params): Response
    {
        $listingId = (int) ($params['fid'] ?? 0);

        [$listing, $fieldRepo] = $this->resolve($listingId);

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $fields = $fieldRepo->getFieldsForListing($listingId);

        // ---- POST: save ----
        if ($req->isPost()) {
            $fieldName = trim((string) $req->post('field_name', ''));
            $label     = trim((string) $req->post('label', ''));
            $type      = trim((string) $req->post('type', 'text'));
            $required  = (string) $req->post('required', '0');
            $options   = trim((string) $req->post('options', ''));

            $v = new Validator([
                'label'    => $label,
                'type'     => $type,
                'required' => $required,
            ]);

            $v->field('label')->required()->maxLength(100);
            // Text Area isn't on the Add Field form, but one that came in with an import
            // has to be able to stay what it is.
            $v->field('type')->required()->in(['text', 'dropdown', 'checkbox', 'radio', 'textarea']);
            $v->field('required')->in(['0', '1']);

            if ($v->fails()) {
                return $this->redirectAfterFieldAction($listingId, true, 'error', implode(' ', $v->allErrors()));
            }

            $updated     = false;
            $fieldsArray = [];

            foreach ($fields as $f) {
                if ($f->name === $fieldName) {
                    $fieldsArray[] = [
                        'name'     => $f->name,
                        'label'    => $label,
                        'type'     => $type,
                        'required' => $required === '1',
                        'options'  => $options,
                    ];
                    $updated = true;
                } else {
                    $fieldsArray[] = [
                        'name'     => $f->name,
                        'label'    => $f->label,
                        'type'     => $f->type,
                        'required' => $f->required,
                        'options'  => $f->options ?? '',
                    ];
                }
            }

            if (!$updated) {
                return $this->redirectAfterFieldAction($listingId, true, 'error', 'Field not found.');
            }

            $fieldRepo->saveFields($listingId, $fieldsArray);

            return $this->redirectAfterFieldAction($listingId, true, 'success', 'Field updated successfully.');
        }

        // ---- GET: show form ----
        $fieldName = trim((string) ($params['name'] ?? ''));
        $current   = null;

        foreach ($fields as $f) {
            if ($f->name === $fieldName) {
                $current = $f;
                break;
            }
        }

        if ($current === null) {
            return $this->redirectAfterFieldAction($listingId, true, 'error', 'Field not found.');
        }

        return $this->adminLayout('admin/listings/fields/edit.php', 'Edit Field', 'listings', [
            'listing' => $listing,
            'field'      => $current,
            'options'    => $current->options,
            'error'      => (string) $req->query('error', ''),
        ], '', [
            $this->crumb($listing->subject, $this->adminUrl('/admin/listings/' . $listing->id . '/edit')),
            $this->crumb('Fields', $this->adminUrl('/admin/listings/' . $listing->id . '/edit?tab=fields')),
            $this->crumb($current->label),
        ]);
    }

    // -----------------------------------------------------------------------
    // POST /admin/listings/{fid}/fields/delete
    // -----------------------------------------------------------------------

    /**
     * Drops the field's column from the member table via ALTER TABLE and removes
     * the field definition from the listing registry row. A column is only dropped
     * when FieldRepo::fieldColumns() says it's this field's own. When it says
     * there isn't one (the column's gone, or it belongs to something else), only
     * the definition goes. If the columns can't be read, nothing changes.
     */
    public function delete(Request $req, array $params): Response
    {
        $listingId = (int) ($params['fid'] ?? 0);
        $fromEdit     = $req->post('from_edit', '') === '1';

        if (!$req->isPost()) {
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', 'Invalid request method.');
        }

        [$listing, $fieldRepo] = $this->resolve($listingId);

        if ($listing === null) {
            return Response::notFound('Listing not found.');
        }

        $fieldName = trim((string) ($params['name'] ?? ''));

        if ($fieldName === '') {
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', 'No field specified.');
        }

        $fields    = $fieldRepo->getFieldsForListing($listingId);
        $remaining = array_values(array_filter($fields, static fn(AdditionalField $f): bool => $f->name !== $fieldName));

        if (count($remaining) === count($fields)) {
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', 'Field not found.');
        }

        try {
            // Drop column first; if it fails, definition is unchanged
            $column = $fieldRepo->fieldColumns($listing->dbprefix, $fields)[$fieldName] ?? null;
            if ($column !== null) {
                $fieldRepo->dropColumn($listing->dbprefix, $column);
            }
        } catch (InvalidArgumentException $e) {
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', $e->getMessage());
        } catch (\RuntimeException $e) {
            error_log("[Luster] Delete Field: '{$fieldName}' on listing #{$listingId} failed: " . $e->getMessage());
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', "Couldn't delete this field because of a database error. Nothing was changed.");
        }

        try {
            $fieldRepo->saveFields($listingId, $this->toArray($remaining));
        } catch (\RuntimeException $e) {
            // Not "nothing changed": the column may be gone. Deleting again finishes
            // the job, because a field with no column has nothing left to drop.
            error_log("[Luster] Delete Field: removing the definition of '{$fieldName}' on listing #{$listingId} failed: " . $e->getMessage());
            return $this->redirectAfterFieldAction($listingId, $fromEdit, 'error', "This field's definition couldn't be removed because of a database error. Try deleting it again.");
        }

        return $this->redirectAfterFieldAction(
            $listingId,
            $fromEdit,
            'success',
            $column !== null
                ? 'Field deleted successfully.'
                : "Field removed. Its column wasn't dropped because it's missing or belongs to another field.",
        );
    }

    // -----------------------------------------------------------------------
    // POST /admin/listings/{fid}/fields/scan-template
    // -----------------------------------------------------------------------

    /** Hard cap on the uploaded template file's size — a small hand-written snippet, not an asset bundle. */
    private const MAX_TEMPLATE_UPLOAD_BYTES = 256 * 1024;

    /**
     * Scans an uploaded legacy template file (Enthusiast's addform.inc.php
     * convention) for <select>/<option>, radio, and checkbox markup, and
     * returns the detected candidates alongside this listing's existing
     * field names for the review step's "apply to field" picker.
     *
     * The uploaded file is never included, required, or eval'd — only ever
     * read as raw text and passed to LegacyFieldTemplateScanner, which strips
     * any PHP tags before parsing the remaining static HTML. No DB writes
     * happen in this action; it's a pure preview.
     *
     * JSON response: {ok, candidates: [{type,label,options,snippet}], existing_fields: [{name,label}]}
     */
    public function scanTemplate(Request $req, array $params): Response
    {
        $listingId = (int) ($params['fid'] ?? 0);

        if (!$req->isPost()) {
            return Response::json(['ok' => false, 'error' => 'Invalid request method.']);
        }

        [$listing, $fieldRepo] = $this->resolve($listingId);

        if ($listing === null) {
            return Response::json(['ok' => false, 'error' => 'Listing not found.']);
        }

        $file = $req->file('template_file');
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return Response::json(['ok' => false, 'error' => 'Please choose a file to upload.']);
        }

        if ((int) ($file['size'] ?? 0) > self::MAX_TEMPLATE_UPLOAD_BYTES) {
            return Response::json(['ok' => false, 'error' => 'File is too large (max 256 KB).']);
        }

        // Only a file this request really uploaded is read, like every other upload.
        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            return Response::json(['ok' => false, 'error' => 'Could not read the uploaded file.']);
        }

        $raw = ExpectedFailure::run(static fn (): string|false => file_get_contents($tmpName));
        if ($raw === false) {
            return Response::json(['ok' => false, 'error' => 'Could not read the uploaded file.']);
        }

        try {
            $candidates = (new LegacyFieldTemplateScanner())->scan($raw);
        } catch (\RuntimeException) {
            return Response::json(['ok' => false, 'error' => "Detect Field Types needs PHP's tokenizer, which this server doesn't have. Set each field's type with its Edit button instead."]);
        }

        if ($candidates === []) {
            return Response::json([
                'ok'              => true,
                'candidates'      => [],
                'existing_fields' => [],
            ]);
        }

        $existingFields = array_map(
            static fn(AdditionalField $f): array => ['name' => $f->name, 'label' => $f->label],
            $fieldRepo->getFieldsForListing($listingId),
        );

        return Response::json([
            'ok'              => true,
            'candidates'      => $candidates,
            'existing_fields' => $existingFields,
        ]);
    }

    // -----------------------------------------------------------------------
    // POST /admin/listings/{fid}/fields/apply-detected
    // -----------------------------------------------------------------------

    /**
     * Applies admin-confirmed field-type mappings detected by scanTemplate().
     * Every mapping must name a field that already exists on this listing —
     * this only ever retypes an existing field, it never creates a new one or
     * touches an arbitrary column name. Whether a field is required stays as it
     * was: the review step doesn't ask.
     *
     * POST body: mappings_json = JSON array of {field_name, type, label, options}
     * JSON response: {ok, updated: <count>} or {ok: false, error}
     */
    public function applyDetected(Request $req, array $params): Response
    {
        $listingId = (int) ($params['fid'] ?? 0);

        if (!$req->isPost()) {
            return Response::json(['ok' => false, 'error' => 'Invalid request method.']);
        }

        [$listing, $fieldRepo] = $this->resolve($listingId);

        if ($listing === null) {
            return Response::json(['ok' => false, 'error' => 'Listing not found.']);
        }

        $posted   = $req->post('mappings_json', '[]');
        $mappings = is_string($posted) ? json_decode($posted, true) : null;
        if (!is_array($mappings) || $mappings === []) {
            return Response::json(['ok' => false, 'error' => 'Nothing to apply.']);
        }

        $existingFields = $fieldRepo->getFieldsForListing($listingId);
        $byName         = [];
        foreach ($existingFields as $f) {
            $byName[$f->name] = $f;
        }

        $updated = 0;
        $fieldsArray = array_map(
            static fn(AdditionalField $f): array => [
                'name' => $f->name, 'label' => $f->label, 'type' => $f->type,
                'required' => $f->required, 'options' => $f->options,
            ],
            $existingFields,
        );

        // A posted value that isn't a string counts as left out.
        $text = static fn(array $mapping, string $key): string => is_string($mapping[$key] ?? null) ? trim($mapping[$key]) : '';

        foreach ($mappings as $mapping) {
            if (!is_array($mapping)) {
                continue;
            }
            $name  = $text($mapping, 'field_name');
            $type  = $text($mapping, 'type');
            $label = $text($mapping, 'label');

            // Reject anything that isn't already a real field on this exact
            // listing, and any type outside the whitelist add()/edit() already
            // enforce — this tool retypes existing fields, nothing more.
            if ($name === '' || !isset($byName[$name]) || !in_array($type, ['text', 'dropdown', 'checkbox', 'radio'], true)) {
                continue;
            }

            // The same limit as the Edit Field form.
            if (mb_strlen($label) > 100) {
                return Response::json(['ok' => false, 'error' => 'A label can be at most 100 characters long. Nothing was changed.']);
            }

            foreach ($fieldsArray as &$entry) {
                if ($entry['name'] === $name) {
                    $entry['label']   = $label !== '' ? $label : $entry['label'];
                    $entry['type']    = $type;
                    $entry['options'] = $text($mapping, 'options');
                    $updated++;
                    break;
                }
            }
            unset($entry);
        }

        if ($updated === 0) {
            return Response::json(['ok' => false, 'error' => 'No matching fields to update.']);
        }

        try {
            $fieldRepo->saveFields($listingId, $fieldsArray);
        } catch (\RuntimeException $e) {
            // Not "nothing changed": the save may have gone through before the error.
            error_log("[Luster] Detect Field Types: saving listing #{$listingId}'s fields failed: " . $e->getMessage());
            return Response::json(['ok' => false, 'error' => "Couldn't save the new field types because of a database error. Check the Current Fields list before trying again."]);
        }

        return Response::json(['ok' => true, 'updated' => $updated]);
    }

    // -----------------------------------------------------------------------
    // Private helpers
    // -----------------------------------------------------------------------

    /**
     * Loads the listing and a FieldRepo instance together.
     *
     * @return array{0: \Luster\Models\Listing|null, 1: FieldRepo}
     */
    private function resolve(int $listingId): array
    {
        $db     = $this->app->getDatabase();
        $config = $this->app->getConfig();

        $listingRepo = new ListingRepo($db, $config);
        $fieldRepo      = new FieldRepo($db, $config);

        return [$listingRepo->getById($listingId), $fieldRepo];
    }

    /**
     * Returns the base URL for the field index of a listing.
     */
    private function indexUrl(int $listingId): string
    {
        return $this->app->getBaseUrl() . '/admin/listings/' . $listingId . '/fields';
    }

    /**
     * Builds the redirect Response after a field action.
     *
     * When $fromEdit is true, the user submitted from within the listing
     * edit page — redirect back there using session flash so the message is
     * displayed by ListingController::edit().
     * Otherwise, redirect to the standalone fields index with a query param.
     */
    private function redirectAfterFieldAction(
        int    $listingId,
        bool   $fromEdit,
        string $type,
        string $message
    ): Response {
        if ($fromEdit) {
            $session = $this->app->getSession();
            if ($type === 'success') {
                $session->set('lstr_flash_success', $message);
            } else {
                $session->set('lstr_flash_error', $message);
            }
            return Response::redirect(
                $this->app->getBaseUrl() . '/admin/listings/' . $listingId . '/edit?tab=fields'
            );
        }

        $param = $type === 'success' ? 'success' : 'error';
        return Response::redirect($this->indexUrl($listingId) . '?' . $param . '=' . urlencode($message));
    }

    /**
     * Converts an array of AdditionalField objects to plain arrays suitable
     * for serialization by FieldRepo::saveFields().
     *
     * @param \Luster\Models\AdditionalField[] $fields
     * @return array<int, array{name: string, label: string, type: string, required: bool, options: string}>
     */
    private function toArray(array $fields): array
    {
        return array_map(fn($f) => [
            'name'     => $f->name,
            'label'    => $f->label,
            'type'     => $f->type,
            'required' => $f->required,
            'options'  => $f->options,
        ], $fields);
    }

}
