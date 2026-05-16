<?php

use Illuminate\Database\Migrations\Migration;
use App\Models\EmailTemplate;
use App\Constants\EmailTemplate as EmailTemplateConst;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $appUrl  = config('app.url');
        $logoUrl = rtrim($appUrl, '/') . '/images/logo.png';
        $appName = "Realorvirtual";

        $template = [
            'id' => (string) Str::uuid(),
            'name'       => EmailTemplateConst::PODCAST_CREATOR_ROLE_ASSIGNED,
            'subject'    => $appName . ' - You\'re Now a Podcast Creator!',
            'body'       => $this->buildTemplate(
                $logoUrl,
                $appName,
                'Welcome to Podcast Creator 🎙️',
                '
                <p class="greeting">Hello {{name}},</p>

                <p class="greeting">
                    Exciting news! Your account on
                    <strong>' . $appName . '</strong>
                    has been upgraded to a <strong>Podcast Creator</strong>.
                </p>

                <p class="greeting">
                    You can now create, manage, and publish podcasts,
                    engage with your audience, and grow your presence on the platform.
                </p>

                <div class="cta-wrap">
                    <a href="{{login_link}}" class="cta-button">
                        Start Creating Podcasts
                    </a>
                </div>

                <p class="greeting">
                    If the button does not work, copy and paste the following link into your browser:
                </p>

                <p class="info-link">
                    {{login_link}}
                </p>

                <p class="greeting">
                    If you did not expect this update or have any concerns,
                    please reach out to our support team.
                </p>
                '
            ),
            'is_active'  => true,
            'updated_by' => null,
            'updated_at' => now(),
        ];

        EmailTemplate::updateOrCreate(
            ['name' => EmailTemplateConst::PODCAST_CREATOR_ROLE_ASSIGNED],
            $template
        );
    }

    public function down(): void
    {
        EmailTemplate::where('name', EmailTemplateConst::PODCAST_CREATOR_ROLE_ASSIGNED)->delete();
    }

    private function buildTemplate(string $logoUrl, string $appName, string $title, string $content): string
    {
        return <<<HTML
<!doctype html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="X-UA-Compatible" content="IE=edge">

<title>{$title}</title>

<style>

@import url("https://fonts.googleapis.com/css2?family=Cinzel:wght@400;600&family=Inter:wght@400;500&display=swap");

*{
margin:0;
padding:0;
box-sizing:border-box;
}

body{
background-color:#0d1020;
font-family:"Inter", Arial, sans-serif;
}

.email-wrapper{
width:100%;
background-color:#0d1020;
padding:40px 20px;
}

.email-container{
max-width:600px;
margin:0 auto;
background-color:#111628;
border-radius:16px;
overflow:hidden;
}

.header{
padding:48px 48px 32px;
text-align:center;
}

.logo-wrap{
display:inline-block;
margin-bottom:36px;
}

.email-title{
font-family:"Cinzel", Georgia, serif;
font-size:22px;
font-weight:400;
color:#e8eaf2;
line-height:1.4;
letter-spacing:0.5px;
text-align:left;
}

.email-body{
padding:8px 48px 40px;
}

.greeting{
font-size:15px;
color:#c5c8d8;
line-height:1.7;
margin-bottom:8px;
}

.brand-inline{
font-family:"Cinzel", Georgia, serif;
font-weight:600;
background:linear-gradient(135deg,#e879b0 0%,#a78bfa 50%,#60a5fa 100%);
-webkit-background-clip:text;
-webkit-text-fill-color:transparent;
}

.cta-wrap{
text-align:center;
padding:32px 0 36px;
}

.cta-button{
display:inline-block;
padding:16px 52px;
border-radius:50px;
font-family:"Inter", Arial, sans-serif;
font-size:15px;
font-weight:600;
color:#1a1030;
text-decoration:none;
background:linear-gradient(
90deg,
#d0d4fe 0%,
#cdf4f8 19.62%,
#d8feee 27.95%,
#f4fbd9 40.65%,
#ffedd7 53.45%,
#ffd1e4 64.36%,
#f0b8ef 80.13%,
#d1a7f3 87.86%,
#c29ff5 100%
);
}

.divider{
height:1px;
background:linear-gradient(90deg,transparent,rgba(167,139,250,0.25),transparent);
margin:0 48px 28px;
}

.info-link{
color:#a78bfa;
word-break:break-all;
}

.email-footer{
padding:20px 48px 36px;
border-top:1px solid rgba(255,255,255,0.05);
}

.footer-text{
font-size:12px;
color:#5a607a;
line-height:1.6;
}

</style>

</head>

<body>

<div class="email-wrapper">

<table class="email-container" width="600" cellpadding="0" cellspacing="0">

<tr>
<td class="header">

<div class="logo-wrap">
<img
src="{$logoUrl}"
alt="{$appName}"
width="160"
style="display:block;width:160px;height:auto;border:0;"
>
</div>

<h1 class="email-title">
{$title}
</h1>

</td>
</tr>

<tr>
<td class="email-body">

{$content}

</td>
</tr>

<tr>
<td>
<div class="divider"></div>
</td>
</tr>

<tr>
<td class="email-footer">

<p class="footer-text">
This is an automated message from
<span class="brand-inline" style="font-size:12px">{$appName}</span>.
Please do not reply.
</p>

</td>
</tr>

</table>

</div>

</body>

</html>
HTML;
    }
};
