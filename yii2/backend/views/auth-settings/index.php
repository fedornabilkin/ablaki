<?php
use yii\helpers\Html;
$this->title = 'Настройки авторизации';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="box box-primary"><div class="box-header with-border"><h3 class="box-title">Вход через Telegram</h3></div>
<div class="box-body">
<?= Html::beginForm(['index'], 'post') ?>
<?= Html::checkbox('enabled', $settings['enabled'], ['value' => '1', 'uncheck' => '0', 'label' => 'Разрешить вход через Telegram']) ?>
<p>Бот: <?= $settings['bot_username'] ? Html::encode('@' . $settings['bot_username']) : 'Ожидается подключение бота' ?></p>
<p><?= $available ? 'Вход доступен.' : 'Для входа нужны подключённый бот, общий ключ API и включённый переключатель.' ?></p>
<?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
<?= Html::endForm() ?>
</div></div>
<?php if ($campaign): $pack = json_decode($campaign['items_json'], true); ?>
<div class="box box-primary"><div class="box-header with-border"><h3 class="box-title">Подарок за подписку на канал</h3></div>
<div class="box-body">
<p>Отдельная выдача. Для включения добавьте подключённого бота в администраторы публичного канала и настройте его токен на сервере.</p>
<?= Html::beginForm(['index'], 'post') ?>
<?= Html::hiddenInput('intent','channel') ?>
<?= Html::hiddenInput('revision',$campaign['revision']) ?>
<p><label>Версия <?= Html::input('number','version', $campaign['version'] ?: 1, ['required'=>true,'min'=>1,'max'=>999999999]) ?></label>
Каждая новая версия позволяет получить приз ещё раз. Для паузы и смены ссылки сохраните прежнюю версию.</p>
<p><label>ID канала <?= Html::textInput('channel_id',$campaign['channel_id'],['required'=>true,'placeholder'=>'-100…']) ?></label>
<label>Публичная ссылка <?= Html::input('url','url',$campaign['url'],['required'=>true,'placeholder'=>'https://t.me/…']) ?></label></p>
<?php foreach (\common\services\auth\TelegramCampaign::GOODS as $code): ?>
<p><label><?= Html::encode($names[$code] ?? $code.' (недоступно)') ?>
<?= Html::input('number','items['.$code.']',$pack[$code] ?? 0,['min'=>0,'max'=>100,'required'=>true]) ?></label></p>
<?php endforeach ?>
<p><?= Html::checkbox('enabled', (bool)$campaign['enabled'], ['value'=>'1','uncheck'=>'0','label'=>'Разрешить выдачу']) ?></p>
<?= Html::submitButton('Сохранить кампанию',['class'=>'btn btn-primary']) ?>
<?= Html::endForm() ?>
</div></div>
<?php endif ?>
