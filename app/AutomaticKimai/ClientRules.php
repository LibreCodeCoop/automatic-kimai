<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use InvalidArgumentException;

/**
 * Worker-configured mapping from observed context to a Kimai project.
 * Only names, sites and repositories the worker typed are ever matched.
 */
final class ClientRules
{
    public const MAX_RULES=40;
    private const KEYS=['name','labels','hosts','repos','customer_id','project_id','activity_id'];

    /** Context recognized as work, but of the profile's default project. */
    public const DEFAULT=-1;

    /** Names of different clients at once: never a reason to publish. */
    public const AMBIGUOUS=-2;

    public static function validate(mixed $rules): void
    {
        if (!is_array($rules)||!array_is_list($rules)||count($rules)>self::MAX_RULES) {
            throw new InvalidArgumentException('Invalid client rules');
        }
        foreach ($rules as $rule) {
            if (!is_array($rule)||array_diff(array_keys($rule),self::KEYS)!==[]) {
                throw new InvalidArgumentException('Invalid client rule');
            }
            foreach (['customer_id','project_id','activity_id'] as $key) {
                if (!is_int($rule[$key]??null)||$rule[$key]<1) {
                    throw new InvalidArgumentException('Client rule needs a customer, project and activity');
                }
            }
            // Display only; never used to match or to choose the project.
            if (!is_string($rule['name']??'')||mb_strlen($rule['name']??'')>200) {
                throw new InvalidArgumentException('Invalid client rule name');
            }
            $signals=0;
            foreach (['labels','hosts','repos'] as $key) {
                $list=$rule[$key]??[];
                if (!is_array($list)||!array_is_list($list)||count($list)>20) {
                    throw new InvalidArgumentException('Invalid client rule '.$key);
                }
                $signals+=count($list);
                foreach ($list as $value) {
                    $valid=is_string($value)&&match($key) {
                        'labels'=>mb_check_encoding($value,'UTF-8')&&trim($value)===$value&&
                            mb_strlen($value)>=3&&mb_strlen($value)<64&&
                            preg_match('/[\x00-\x1f\x7f]/',$value)===0,
                        'hosts'=>preg_match(Profile::HOST_PATTERN,$value)===1,
                        'repos'=>preg_match('~^[a-z0-9_.-]{1,100}(?:/[a-z0-9_.-]{1,100})?$~D',$value)===1,
                    };
                    if (!$valid)throw new InvalidArgumentException('Invalid client rule '.$key);
                }
            }
            if ($signals===0)throw new InvalidArgumentException('Client rule needs a name, site or repository');
        }
    }

    /** @return list<string> */
    public static function values(array $rules,string $key): array
    {
        return array_values(array_unique(array_merge([],...array_map(
            static fn($rule)=>$rule[$key]??[],$rules))));
    }

    /**
     * Index of the matching rule, DEFAULT for work of the default project,
     * AMBIGUOUS when it points to several clients, or null when the context
     * alone says nothing about the client (an unnamed terminal or chat).
     */
    public static function match(array $event,Profile $profile): ?int
    {
        $seen=[
            ...self::strings($event['client_labels']??[]),
            ...self::strings($event['chat_context']['topic_hints']??[]),
            ...self::strings($event['desktop_context']['topic_hints']??[]),
            ...self::strings([$event['messenger_hint']['client_hint']??null]),
        ];
        $byLabel=self::matching($profile,'labels',$seen);
        if (count($byLabel)===1)return $byLabel[0];
        if ($byLabel!==[])return self::AMBIGUOUS;
        $url=(string)($event['url']??'');
        if (($event['url_kind']??'')==='github') {
            $path=explode('/',trim((string)parse_url($url,PHP_URL_PATH),'/'));
            // The most specific rule wins: a repository over its owner.
            foreach ([implode('/',array_slice($path,0,2)),$path[0]] as $name) {
                $found=self::matching($profile,'repos',[$name]);
                if (count($found)===1)return $found[0];
                if ($found!==[])return self::AMBIGUOUS;
            }
        }
        $host=parse_url($url,PHP_URL_HOST);
        if (is_string($host)&&$host!=='') {
            $found=self::matching($profile,'hosts',[$host]);
            if (count($found)===1)return $found[0];
            if ($found!==[])return self::AMBIGUOUS;
        }
        $topics=[
            ...self::strings($event['chat_context']['topic_hints']??[]),
            ...self::strings($event['desktop_context']['topic_hints']??[]),
        ];
        if (($event['url_kind']??'')==='chat'||!empty($event['chat_context'])) {
            return $topics===[]?null:self::DEFAULT;
        }
        return in_array(DesktopApps::kind($event['app']??null),DesktopApps::WORK_KINDS,true)?
            null:self::DEFAULT;
    }

    private static function strings(mixed $values): array
    {
        return is_array($values)?array_values(array_filter($values,'is_string')):[];
    }

    /** @return list<int> */
    private static function matching(Profile $profile,string $key,array $values): array
    {
        $rules=$profile->get('client_rules');
        $values=array_map(static fn($v)=>mb_strtolower(trim($v)),$values);
        $found=[];
        foreach ($rules as $index=>$rule) {
            foreach ($rule[$key]??[] as $wanted) {
                $wanted=mb_strtolower($wanted);
                if ($key==='hosts') {
                    // Collected sites are normalized (www.claude.ai → claude.ai).
                    $wanted=parse_url(ActivityWatchClient::safeUrl('https://'.$wanted)[0],PHP_URL_HOST)?:$wanted;
                }
                if (in_array($wanted,$values,true)) {
                    $found[]=self::sameDestination($rules,$rule,$profile);
                    break;
                }
            }
        }
        return array_values(array_unique($found));
    }

    /** Rules that lead to one project are one client, not competing ones. */
    private static function sameDestination(array $rules,array $rule,Profile $profile): int
    {
        $target=self::target($rule);
        if ($target===Reconciler::target([],$profile))return self::DEFAULT;
        foreach ($rules as $index=>$other)if (self::target($other)===$target)return $index;
        return self::DEFAULT;
    }

    /** @return array{customer_id:int,project_id:int,activity_id:int} */
    public static function target(array $rule): array
    {
        return [
            'customer_id'=>$rule['customer_id'],'project_id'=>$rule['project_id'],
            'activity_id'=>$rule['activity_id'],
        ];
    }
}
