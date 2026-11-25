<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The spam questions row editor, shared by Settings (Spam Filtering, the
 collective's questions) and the Security Questions on a listing's Forms tab. One row per
 question: the question, and its accepted answers separated by commas.
 Expects $qRows, a list of ['question' => string, 'answers' => string], drawn
 as given. Add Question and Remove are handled in admin.js (data-q-*), which
 copies the empty row in the <template>. FormQuestionsController saves it.
*/

use Luster\Core\View;
use Luster\Support\FormQuestions;

$qQuestionMax = FormQuestions::MAX_QUESTION_LENGTH;
?>
<div data-q-editor>
  <div class="q-rows" data-q-rows>
    <?php foreach ($qRows as $qRow): ?>
    <div class="q-row" data-q-row>
      <input type="text" name="q_question[]" class="form" placeholder="Question" aria-label="Question"
             maxlength="<?= $qQuestionMax ?>" value="<?= View::e($qRow['question']) ?>">
      <input type="text" name="q_answers[]" class="form" placeholder="Accepted answers, separated by commas"
             aria-label="Accepted answers, separated by commas" value="<?= View::e($qRow['answers']) ?>">
      <button type="button" class="btn btn-quaternary btn-sm q-remove-btn" data-q-remove><?= View::icon('delete') ?> Remove</button>
    </div>
    <?php endforeach; ?>
  </div>
  <template data-q-template>
    <div class="q-row" data-q-row>
      <input type="text" name="q_question[]" class="form" placeholder="Question" aria-label="Question"
             maxlength="<?= $qQuestionMax ?>">
      <input type="text" name="q_answers[]" class="form" placeholder="Accepted answers, separated by commas"
             aria-label="Accepted answers, separated by commas">
      <button type="button" class="btn btn-quaternary btn-sm q-remove-btn" data-q-remove><?= View::icon('delete') ?> Remove</button>
    </div>
  </template>
  <button type="button" class="btn btn-tertiary btn-sm" data-q-add><?= View::icon('add') ?> Add Question</button>
</div>
