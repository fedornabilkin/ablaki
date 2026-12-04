<?php
use common\services\referral\ContestFund;
use yii\helpers\Html;

$this->title = 'Реферальные конкурсы';
$this->params['breadcrumbs'][] = $this->title;
$labels = [];
foreach ($catalog as $code=>$item) {
    $labels[$code] = $item['name'].' · '.($item['price'] === null ? 'укажите оценку' : $item['price'].' Cr');
}
$format = static fn($at) => (new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
?>
<div class="box box-primary"><div class="box-body">
<h2>Еженедельные конкурсы</h2>
<?php if ($weeklyEnabled === null): ?>
<p>Расписание станет доступно после обновления базы данных.</p>
<?php else: ?>
<?= Html::beginForm(['index'], 'post') ?>
<?= Html::hiddenInput('action', 'weekly-schedule') ?>
<label class="weekly-contest-switch">
    <?= Html::checkbox('enabled', $weeklyEnabled, ['value' => '1', 'uncheck' => '0', 'role' => 'switch',
        'aria-describedby' => 'weekly-period', 'onchange' => 'this.form.submit()']) ?>
    Запускать конкурс каждую неделю
</label>
<p id="weekly-period">Изменения действуют с ближайшего понедельника, 00:00 по Москве. Текущий конкурс завершится по расписанию.</p>
<noscript><?= Html::submitButton('Сохранить расписание', ['class' => 'btn btn-primary']) ?></noscript>
<?= Html::endForm() ?>
<?php endif ?>
</div></div>
<div class="box box-primary"><div class="box-body">
<h2>Новый конкурс</h2>
<?= Html::beginForm(['index'],'post') ?>
<?php if ($error): ?><p class="alert alert-danger" role="alert"><?= Html::encode($error) ?></p><?php endif ?>
<label>Название <?= Html::textInput('title',$form['title'] ?? '',['required'=>true,'maxlength'=>120,'class'=>'form-control']) ?></label>
<label>Начало по Москве <?= Html::input('datetime-local','start',$form['start'] ?? '',['required'=>true,'class'=>'form-control']) ?></label>
<label>Окончание по Москве <?= Html::input('datetime-local','end',$form['end'] ?? '',['required'=>true,'class'=>'form-control']) ?></label>
<p>Задайте состав одного набора для каждого места. Расчёт подберёт целое число таких наборов, чтобы разделить фонд по стоимости. Для позиции без цены в экономике укажите конкурсную оценку за единицу в Cr.</p>
<?php foreach (ContestFund::SHARES as $place=>$share): ?>
<fieldset class="form-group"><legend><?= $place ?> место · <?= $share ?>%</legend>
<div class="prize-rows">
<?php foreach (($form['item'][$place] ?? ['']) as $i=>$code): ?>
<div class="form-inline prize-row">
<?= Html::dropDownList("item[$place][]",$code,$labels,['prompt'=>'Выберите позицию','class'=>'form-control','aria-label'=>'Позиция']) ?>
<?= Html::input('number',"qty[$place][]",$form['qty'][$place][$i] ?? 1,['min'=>1,'max'=>500000,'class'=>'form-control','aria-label'=>'Количество в наборе','title'=>'Количество в наборе']) ?>
<?= Html::input('number',"price[$place][]",$form['price'][$place][$i] ?? '',['min'=>'0.0001','step'=>'0.0001','class'=>'form-control','aria-label'=>'Оценка за единицу','placeholder'=>'Оценка, Cr']) ?>
<?= Html::button('Убрать',['class'=>'btn btn-default remove-row']) ?>
</div>
<?php endforeach ?>
</div>
<?= Html::button('Добавить позицию',['class'=>'btn btn-default add-row']) ?>
</fieldset>
<?php endforeach ?>
<?= Html::submitButton('Рассчитать фонд',['name'=>'action','value'=>'preview','class'=>'btn btn-default']) ?>
<?php if ($fund): ?>
<h3>Призовой фонд · <?= Html::encode($fund['total']) ?> Cr</h3>
<ul>
<?php foreach (ContestFund::SHARES as $place=>$share): ?>
<li><?= $place ?> место · <?= $share ?>% · <?= Html::encode($fund['values'][$place]) ?> Cr
<ul><?php foreach ($fund['contents'][$place] as $code=>$qty): ?>
<li><?= Html::encode($fund['names'][$code]) ?> × <?= $qty ?></li>
<?php endforeach ?></ul></li>
<?php endforeach ?></ul>
<?= Html::hiddenInput('digest',$digest) ?>
<?= Html::submitButton('Запланировать конкурс',['name'=>'action','value'=>'publish','class'=>'btn btn-primary']) ?>
<?php endif ?>
<?= Html::endForm() ?>
</div></div>
<h2>Последние конкурсы</h2>
<?php if (!$rounds): ?><p>Конкурсов пока нет.</p><?php else: ?>
<table class="table"><thead><tr><th>Название</th><th>Период по Москве</th><th>Состояние</th><th>Фонд</th></tr></thead><tbody>
<?php foreach ($rounds as $round): ?><tr>
<td><?= Html::encode($round['title'] ?? 'Недельный конкурс') ?></td>
<td><?= $round['starts_at'] ? $format($round['starts_at']).' — '.$format($round['ends_at']) : Html::encode($round['week']) ?></td>
<td><?= $round['closed_at'] ? 'Завершён' : ($round['starts_at']>time() ? 'Запланирован' : ($round['ends_at']>time() ? 'Идёт' : 'Подведение итогов')) ?></td>
<td><?php if ($round['fund_json']): $saved = json_decode($round['fund_json'],true,16,JSON_THROW_ON_ERROR); ?>
<details><summary><?= Html::encode($saved['total']) ?> Cr</summary><ol>
<?php foreach ($saved['contents'] as $place=>$basket): ?><li><?= Html::encode($saved['values'][$place]) ?> Cr ·
<?= Html::encode(implode(', ',array_map(static fn($code) => $saved['names'][$code].' × '.$basket[$code],array_keys($basket)))) ?></li>
<?php endforeach ?></ol></details><?php else: ?>—<?php endif ?></td>
</tr><?php endforeach ?></tbody></table><?php endif ?>
<?php
$this->registerJs(<<<'JS'
document.querySelectorAll('.add-row').forEach(button => button.addEventListener('click', () => {
    const rows = button.previousElementSibling;
    const row = rows.firstElementChild.cloneNode(true);
    row.querySelector('select').selectedIndex = 0;
    row.querySelectorAll('input')[0].value = '1';
    row.querySelectorAll('input')[1].value = '';
    rows.appendChild(row);
}));
document.querySelectorAll('.prize-rows').forEach(rows => rows.addEventListener('click', event => {
    if (!event.target.classList.contains('remove-row')) return;
    if (rows.children.length > 1) event.target.closest('.prize-row').remove();
    else rows.querySelector('select').selectedIndex = 0;
}));
JS);
