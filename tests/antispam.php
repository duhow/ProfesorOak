<?php
// Run with PHP CLI: php tests/antispam.php. No network or database required.
require_once __DIR__ . '/../application/libraries/StrictAntispam.php';

function check($condition, $label){
    if(!$condition){ throw new RuntimeException($label); }
}

class SpamSender {
    public $calls = array();
    public $failure = NULL;
    function delete($message, $chat){
        $this->calls[] = array('delete', $message, $chat);
        if($this->failure === 'throw-delete'){ throw new RuntimeException('test deletion failure'); }
        return $this->failure !== 'delete';
    }
    function ban($user, $chat){
        $this->calls[] = array('ban', $user, $chat);
        if($this->failure === 'throw-ban'){ throw new RuntimeException('test ban failure'); }
        return $this->failure !== 'ban';
    }
}
class SpamTelegram {
    public $send;
    public $update;
    public $group = TRUE;
    public $user;
    public $chat;
    public $callback = FALSE;
    public $new_user = FALSE;
    public $left_user = FALSE;
    public $update_id = 1;
    function __construct($message, $key = 'message'){
        $this->send = new SpamSender();
        $this->update = array($key => array_merge(array(
            'message_id' => 31, 'chat' => array('id' => -100),
            'from' => array('id' => 42)
        ), $message));
    }
    function dump(){ return $this->update; }
    function is_chat_group(){ return $this->group; }
}
class SpamSettings {
    public $mode = '2';
    function settings($chat, $key){ return $this->mode; }
}

$spam = array(
    array('text' => 'Visit https://example.org/path'),
    array('text' => 'Visit www.example.org'),
    array('text' => 'example.xyz/invite'),
    array('text' => 't.me/+invite'),
    array('text' => 'telegram.me/joinchat/invite'),
    array('text' => 'ftp://example.org/file'),
    array('text' => 'custom+scheme://host/path'),
    array('text' => 'mailto:spam@example.org'),
    array('text' => 'tg://resolve?domain=spam'),
    array('text' => 'tg:resolve?domain=spam'),
    array('text' => 'https://192.0.2.1/invite'),
    array('text' => '192.0.2.1/invite'),
    array('text' => '例子.中国/invite'),
    array('text' => 'Contact @spam_bot'),
    array('text' => 'Call +34 612 345 678'),
    array('text' => 'Call (212) 555-0199'),
    array('text' => 'Call 612345678'),
    array('text' => 'Call 612345678 698765432'),
    array('contact' => array('phone_number' => '+34612345678', 'first_name' => 'Join')),
    array('text' => 'Call 212.555.0199'),
    array('caption' => 'Join @spam_bot'),
    array('caption' => 'https://example.org'),
    array('caption' => '+1 (212) 555-0199'),
);
foreach(array('url', 'text_link', 'mention', 'phone_number') as $type){
    foreach(array('entities', 'caption_entities') as $field){
        $spam[] = array($field => array(array('type' => $type, 'offset' => 3, 'length' => 4)));
    }
}
$cases = 0;
foreach(array('message', 'edited_message') as $key){
    foreach($spam as $message){
        $telegram = new SpamTelegram($message, $key);
        check(StrictAntispam::moderate($telegram, new SpamSettings()), 'Spam was not handled');
        check($telegram->send->calls === array(
            array('delete', 31, -100), array('ban', 42, -100)
        ), 'Delete and permanent ban must target the current sender and message');
        $cases++;
    }
}
foreach(array('Hello everyone', 'Pokémon #123', 'Level 40', '2026-11-19',
    'Meet at 12:30', 'user@example.org', '123456', 'word@username') as $text){
    $telegram = new SpamTelegram(array('text' => $text));
    check(!StrictAntispam::moderate($telegram, new SpamSettings()), 'False positive: ' . $text);
    check(!$telegram->send->calls, 'Clean messages must have no side effects');
}
foreach(array(NULL, FALSE, 0, '0', TRUE, 1, '1', '02', '2extra') as $mode){
    $settings = new SpamSettings();
    $settings->mode = $mode;
    $telegram = new SpamTelegram(array('text' => 'https://example.org'));
    check(!StrictAntispam::moderate($telegram, $settings), 'Other modes must remain unchanged');
    check(!$telegram->send->calls, 'Other modes must have no strict-mode side effects');
}
$settings = new SpamSettings();
$settings->mode = 2;
check(StrictAntispam::moderate(new SpamTelegram(array('text' => '@spam_bot')), $settings),
    'Integer mode must work');
foreach(array('delete', 'ban', 'throw-delete', 'throw-ban') as $failure){
    $telegram = new SpamTelegram(array('text' => '@spam_bot'));
    $telegram->send->failure = $failure;
    check(StrictAntispam::moderate($telegram, new SpamSettings()), 'Failure must stop downstream processing');
    check(count($telegram->send->calls) === 2, 'Both API actions must be attempted independently');
}
$telegram = new SpamTelegram(array('text' => 'Hello', 'reply_to_message' => array('text' => '@spam_bot')));
check(!StrictAntispam::moderate($telegram, new SpamSettings()), 'Do not scan quoted messages');
$telegram = new SpamTelegram(array('text' => '@spam_bot'), 'callback_query');
check(!StrictAntispam::moderate($telegram, new SpamSettings()), 'Do not moderate callbacks');
$telegram = new SpamTelegram(array('text' => '@spam_bot'));
$telegram->group = FALSE;
check(!StrictAntispam::moderate($telegram, new SpamSettings()), 'Do not moderate private chats');
$telegram = new SpamTelegram(array('text' => '@spam_bot', 'sender_chat' => array('id' => -200)));
check(StrictAntispam::moderate($telegram, new SpamSettings()), 'Delete sender-chat spam');
check($telegram->send->calls === array(array('delete', 31, -100)), 'Never ban a synthetic sender-chat user');

// Verify the real controller stops before any base plugin or forwarding.
class CI_Controller {}
define('BASEPATH', __DIR__);
require_once __DIR__ . '/../application/controllers/Main.php';
class SpamLoader {
    function driver($name){}
    function model($name){}
}
class SpamPlugin {
    function load_all($base){ throw new RuntimeException('Spam reached base plugins'); }
}
class ControllerSettings extends SpamSettings {
    function load_settings($ids){}
    function user_firstload($id){ throw new RuntimeException('Spam reached user processing'); }
}
#[AllowDynamicProperties]
class SpamController extends Main {
    function __construct(){}
    function _update_chat(){}
    function log($message){}
}
define('APPPATH', __DIR__ . '/../application/');
$controller = new SpamController();
$controller->telegram = new SpamTelegram(array('text' => '@spam_bot'));
$controller->telegram->user = (object) array('id' => 42);
$controller->telegram->chat = (object) array('id' => -100);
$controller->telegram->callback = FALSE;
$controller->telegram->new_user = FALSE;
$controller->telegram->left_user = FALSE;
$controller->telegram->update_id = 1;
$controller->load = new SpamLoader();
$controller->pokemon = new ControllerSettings();
$controller->plugin = new SpamPlugin();
$controller->index();
check(count($controller->telegram->send->calls) === 2, 'Controller must enforce strict mode');
echo "OK: $cases spam cases; clean messages, modes, failures, and controller ordering\n";
