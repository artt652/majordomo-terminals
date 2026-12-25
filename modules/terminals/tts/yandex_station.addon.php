<?php
/*
 * Yandex speakers with Alice (the yadevices module): she says the phrase herself, no voice files are needed.
 * Local connection when the station has an address and a token, otherwise the Yandex cloud.
 */

include_once(DIR_MODULES . 'terminals/terminals_settings.inc.php');

class yandex_station extends tts_addon
{
    const PORT = 1961;
    // yadevices passes local commands through operations_queue, char(255)
    const LOCAL_LENGTH = 240;
    const CLOUD_LENGTH = 99;

    public $title = 'Yandex Station';
    public $description = '';
    private $station = null;
    private static $volumes = array();

    function __construct($terminal)
    {
        parent::__construct($terminal);
        $this->description = terminalsLang('TERMINALS_DESC_YANDEX_STATION');
        if (!$this->ready()) {
            $this->description .= ' <b>' . terminalsLang('TERMINALS_YANDEX_NO_MODULE') . '</b>';
        } elseif ($this->selected()) {
            $station = $this->station();
            if (empty($station['ID'])) {
                $this->description .= ' <b>' . terminalsLang('TERMINALS_YANDEX_NOT_FOUND') . '</b>';
            } elseif ((int)$station['TTS'] > 0) {
                $this->description .= ' <b>' . terminalsLang('TERMINALS_YANDEX_TWICE') . '</b>';
            }
        }
    }

    function settingsFields()
    {
        $options = array('' => terminalsLang('TERMINALS_YANDEX_AUTO'));
        if ($this->ready()) {
            foreach (SQLSelect("SELECT IOT_ID, TITLE FROM yastations WHERE IOT_ID!='' ORDER BY TITLE") as $row) {
                $options[$row['IOT_ID']] = $row['TITLE'];
            }
        }
        return array(
            array('NAME' => 'STATION', 'TITLE' => terminalsLang('TERMINALS_YANDEX_STATION'), 'TYPE' => 'select', 'OPTIONS' => $options),
            array('NAME' => 'MESSAGE_VOLUME', 'TITLE' => terminalsLang('TERMINALS_MESSAGE_VOLUME'), 'TYPE' => 'number',
                'HINT' => terminalsLang('TERMINALS_MESSAGE_VOLUME_HINT')),
        );
    }

    public function say($phrase, $level = 0)
    {
        $station = $this->station();
        $phrase = $this->cleanPhrase($phrase);
        if (empty($station['ID']) || $phrase == '') {
            return false;
        }
        try {
            $module = $this->module();
            if (!$this->isLocal()) {
                if (empty($module->config['AUTHORIZED']) || $station['TTS_SCENARIO'] == '') {
                    DebMes('Yandex station ' . $station['TITLE'] . ': no local connection and the cloud is not set up in yadevices', 'terminals');
                    return false;
                }
                if (mb_strlen($phrase, 'UTF-8') > self::CLOUD_LENGTH) {
                    DebMes('Yandex station ' . $station['TITLE'] . ': the phrase is cut to ' . self::CLOUD_LENGTH . ' characters (cloud)', 'terminals');
                }
                return (bool)$module->sendCloudTTS($station['IOT_ID'], $phrase);
            }
            $volume = $this->messageVolume();
            if ($volume && $this->currentVolume() !== null && $volume != $this->currentVolume()) {
                $this->setVolume($volume);
            }
            if (mb_strlen($phrase, 'UTF-8') > self::LOCAL_LENGTH) {
                return is_array($module->sendGlagol('text', $phrase, $station['DEVICE_TOKEN'], $station['IP']));
            }
            return (bool)$module->sendCommandToStation($station, 'text', $phrase);
        } catch (Throwable $e) {
            DebMes('Yandex station ' . $station['TITLE'] . ': ' . $e->getMessage(), 'terminals');
            return false;
        }
    }

    public function ask($phrase, $level = 0)
    {
        $station = $this->station();
        // yadevices asks by itself when the name in the question matches the station
        if (!empty($station['ALLOW_ASK'])) {
            foreach (array('NAME', 'TITLE') as $key) {
                if (!empty($this->terminal[$key]) && mb_stripos($station['TITLE'], $this->terminal[$key], 0, 'UTF-8') !== false) {
                    return true;
                }
            }
        }
        return $this->say($phrase, $level);
    }

    // The device speaks by itself: voice files and text without voice are not for it
    public function ownVoice()
    {
        return true;
    }

    public function useQueue()
    {
        return true;
    }

    public function queueLanes()
    {
        return array('voice');
    }

    // Alice resumes the music herself, only the volume has to be restored
    public function saveState()
    {
        $volume = $this->messageVolume() ? $this->currentVolume() : null;
        return $volume !== null ? array('volume' => $volume) : array();
    }

    public function restoreState($state)
    {
        if (!isset($state['volume']) || !$this->isLocal()) {
            return false;
        }
        try {
            return $this->setVolume((int)$state['volume']);
        } catch (Throwable $e) {
            DebMes('Yandex station: ' . $e->getMessage(), 'terminals');
            return false;
        }
    }

    // Is Alice still speaking
    public function isPlaying()
    {
        if (!$this->isLocal()) {
            return false;
        }
        $status = $this->status();
        return isset($status['state']['aliceState']) && in_array($status['state']['aliceState'], array('SPEAKING', 'BUSY'), true);
    }

    function deviceAddress()
    {
        $station = $this->station();
        return $this->isLocal() ? array($station['IP'], self::PORT) : array('', 0);
    }

    private function ready()
    {
        static $ready = null;
        if ($ready === null) {
            $ready = is_file(DIR_MODULES . 'yadevices/yadevices.class.php') && count(SQLSelect("SHOW TABLES LIKE 'yastations'")) > 0;
        }
        return $ready;
    }

    private function module()
    {
        static $module = null;
        if ($module === null) {
            include_once(DIR_MODULES . 'yadevices/yadevices.class.php');
            $module = new yadevices();
        }
        $module->getConfig();
        return $module;
    }

    private function selected()
    {
        return isset($this->terminal['TTS_TYPE']) && $this->terminal['TTS_TYPE'] == 'yandex_station';
    }

    private function settings()
    {
        return terminalsAddonSettings($this->terminal, 'tts', 'yandex_station');
    }

    // The chosen station, otherwise the one with the address or the title of the terminal
    private function station()
    {
        if ($this->station !== null) {
            return $this->station;
        }
        $this->station = array();
        if (!$this->ready()) {
            return $this->station;
        }
        $settings = $this->settings();
        if (!empty($settings['STATION'])) {
            $where = array('IOT_ID' => $settings['STATION']);
        } else {
            $where = array('IP' => isset($this->terminal['HOST']) ? trim((string)$this->terminal['HOST']) : '',
                'TITLE' => isset($this->terminal['TITLE']) ? trim((string)$this->terminal['TITLE']) : '');
        }
        foreach ($where as $column => $value) {
            $rec = ($value != '') ? SQLSelectOne("SELECT * FROM yastations WHERE $column='" . DBSafe($value) . "' LIMIT 1") : array();
            if (!empty($rec['ID'])) {
                $this->station = $rec;
                break;
            }
        }
        return $this->station;
    }

    private function isLocal()
    {
        $station = $this->station();
        return !empty($station['IP']) && !empty($station['DEVICE_TOKEN']);
    }

    private function status()
    {
        $station = $this->station();
        try {
            $status = $this->module()->getStatus($station['DEVICE_TOKEN'], $station['IP']);
        } catch (Throwable $e) {
            DebMes('Yandex station ' . $station['TITLE'] . ': no state, ' . $e->getMessage(), 'terminals');
            return array();
        }
        return is_array($status) ? $status : array();
    }

    // 1-10, 0 - not set
    private function messageVolume()
    {
        $settings = $this->settings();
        $volume = isset($settings['MESSAGE_VOLUME']) ? (int)$settings['MESSAGE_VOLUME'] : 0;
        return ($volume > 0 && $volume <= 100 && $this->isLocal()) ? max(1, (int)round($volume / 10)) : 0;
    }

    // 0-10 from the station itself (the table of yadevices lags behind), null - unknown: nothing to restore later
    private function currentVolume()
    {
        $station = $this->station();
        if (!array_key_exists($station['ID'], self::$volumes)) {
            $status = $this->status();
            self::$volumes[$station['ID']] = isset($status['state']['volume']) ? (int)round($status['state']['volume'] * 10) : null;
        }
        return self::$volumes[$station['ID']];
    }

    private function setVolume($volume)
    {
        // a string: 0 == '' in PHP 7
        $value = str_replace(',', '.', (string)(max(0, min(10, $volume)) / 10));
        $station = $this->station();
        self::$volumes[$station['ID']] = $volume;
        return (bool)$this->module()->sendCommandToStation($station, 'setVolume', $value);
    }

    private function cleanPhrase($phrase)
    {
        // ^ separates parameters in the queue of yadevices, its table keeps no 4-byte characters
        $phrase = preg_replace('/[\x{10000}-\x{10FFFF}\x{FE0F}\x{200D}]/u', '', str_replace('^', ' ', strip_tags((string)$phrase)));
        $phrase = trim(preg_replace('/\s+/u', ' ', $phrase));
        // yadevices encodes with JSON_NUMERIC_CHECK: a bare number would not be a string
        return is_numeric($phrase) ? $phrase . ' .' : $phrase;
    }
}
