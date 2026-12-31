<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

/** Extract only configured labels; raw foreground titles are never persisted. */
final class WorkContextMatcher
{
    public static function topics(mixed $title,array $allowed): array
    {
        if (!is_string($title)||$title==='')return [];
        $title=mb_substr($title,0,500);
        $matched=[];
        foreach ($allowed as $hint) {
            if (!is_string($hint)||trim($hint)===''||mb_strlen($hint)>64)continue;
            if (preg_match('~(?<![\p{L}\p{N}])'.preg_quote(trim($hint),'~').'(?![\p{L}\p{N}])~iu',$title)===1) {
                $matched[]=$hint;
                if (count($matched)>=8)break;
            }
        }
        return array_values(array_unique($matched));
    }

    public static function approvedTopic(mixed $topic,array $allowed): bool
    {
        if (!is_string($topic)||trim($topic)==='')return false;
        foreach ($allowed as $hint) {
            if (is_string($hint)&&mb_strtolower(trim($topic))===mb_strtolower(trim($hint)))return true;
        }
        return false;
    }

    private static function normalizeTitle(string $title): string
    {
        // Telegram Desktop surrounds the title with bidi controls on Linux.
        $title=preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u','',$title)??'';
        return trim($title);
    }

    public static function telegramTitles(Profile $profile): array
    {
        $labels=$profile->workEvidenceLabels();
        $titles=$profile->get('work_messenger_group_titles');
        $result=[];$counts=[];
        if ($profile->get('work_messenger_dialog_ids')===[]) {
            // Legacy profiles can only match an exact explicitly configured title.
            foreach ($labels as $label)$titles[]=$label;
        }
        foreach ($titles as $title) {
            if (!is_string($title))continue;
            $key=self::normalizeTitle($title);
            if ($key==='')continue;
            $counts[$key]=($counts[$key]??0)+1;
            $hint=TelegramSource::allowedDialog($title,$labels);
            if ($hint!==null)$result[$key]=$hint;
        }
        foreach ($counts as $title=>$count) {
            if ($count!==1)unset($result[$title]);
        }
        return $result;
    }

    public static function telegramScope(Profile $profile): string
    {
        return CanonicalJson::digest([
            'profile'=>$profile->get('profile_id'),
            'ids'=>$profile->get('work_messenger_dialog_ids'),
            'titles'=>$profile->get('work_messenger_group_titles'),
            'labels'=>$profile->workEvidenceLabels(),
        ],false);
    }

    /** A failed collection may retain old data, not revoked source consent. */
    public static function currentEvidence(array $events,Profile $profile,array $sources): array
    {
        $scope=self::telegramScope($profile);
        foreach ($events as &$event) {
            $chat=$event['chat_context']??null;
            if (is_array($chat)) {
                $source=match($chat['app_context']??null) {
                    'chatgpt'=>'chatgpt_browser',
                    'claude_browser'=>'claude_browser',
                    'gemini_browser'=>'gemini_browser',
                    default=>null,
                };
                if ($source===null||!($sources[$source]??false)) {
                    $event['chat_context']['topic_hints']=[];
                    $event['client_labels']=[];
                }
            }
            if (!($sources['ai_desktop']??false)&&isset($event['desktop_context'])) {
                // Its title was read only under this source's consent.
                $event['desktop_context']=null;$event['client_labels']=[];
            }
            $hint=$event['messenger_hint']??null;
            if (is_array($hint)&&(!($sources['telegram']??false)||
                (isset($hint['scope_digest'])&&$hint['scope_digest']!==$scope))) {
                $event['messenger_hint']=null;
            }
        }
        unset($event);
        return $events;
    }

    public static function telegram(mixed $app,mixed $title,array $titles): ?array
    {
        if (!is_string($app)||!is_string($title)||strlen($title)>2000||
            !preg_match('/^(?:telegram(?:desktop)?(?:\.exe)?|telegram desktop|org\.telegram\.desktop(?:[._-][a-z0-9._-]+)?)$/iD',$app)) {
            return null;
        }
        $title=self::normalizeTitle($title);
        // Strip only the observed unread-count decoration, not arbitrary text.
        $stripped=preg_replace('/\s+[–—-]\s+\([0-9]+\)$/u','',$title)??'';
        if ($stripped!==$title&&isset($titles[$stripped],$titles[$title]))return null;
        return $titles[$title]??$titles[$stripped]??null;
    }
}
