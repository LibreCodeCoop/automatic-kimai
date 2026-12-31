<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

/** Closed list of foreground applications with a meaning for classification. */
final class DesktopApps
{
    public const WORK_KINDS=['editor','terminal'];

    private const PATTERNS=[
        'editor'=>'/^(?:code(?:-oss|-insiders)?|vscode|visual studio code|(?:vs)?codium|cursor|zed|dev\.zed\.zed|sublime_text|subl|(?:org\.kde\.)?kate|gvim|nvim-qt|emacs|(?:jetbrains-)?(?:phpstorm|pycharm|webstorm|idea|goland|rubymine|clion|rider)(?:-[a-z]+)?(?:64)?|com\.visualstudio\.code|com\.vscodium\.codium)(?:\.exe)?$/iD',
        'terminal'=>'/^(?:terminator|(?:org\.kde\.)?konsole|gnome-terminal(?:-server)?|org\.gnome\.(?:terminal|console|ptyxis)|xterm|alacritty|kitty|(?:org\.wezfurlong\.)?wezterm(?:-gui)?|(?:com\.gexperts\.)?tilix|foot|xfce4-terminal|iterm2?|terminal|windowsterminal)(?:\.exe)?$/iD',
        'ai_desktop'=>'/^(?:com\.anthropic\.claude|claude(?:-desktop)?|chatgpt|com\.openai\.chat)(?:\.exe)?$/iD',
    ];

    public static function kind(mixed $app): ?string
    {
        if (!is_string($app))return null;
        foreach (self::PATTERNS as $kind=>$pattern) {
            if (preg_match($pattern,$app)===1)return $kind;
        }
        return null;
    }
}
