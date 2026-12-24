# Builds the static site from _src.
#   powershell -ExecutionPolicy Bypass -File website\build.ps1
#
# Each page in _src\pages starts with front-matter comments:
#   <!-- title: ... -->        page <title>
#   <!-- description: ... -->  meta description
#   <!-- bodyclass: ... -->    classes on <body> (add "has-dark-hero" for pages that open on a dark image)
#   <!-- nav: ... -->          header item to mark as current (projects, constructions, about, gallery, contact)
#   <!-- og: ... -->           optional share image path
#   <!-- robots: noindex -->   keep the page out of search results and the sitemap
#
# Shortcodes expanded everywhere:
#   {{i:name}}                       inline SVG icon from _src\icons.ps1
#   <!-- include:name key="value" --> partial from _src\partials\name.html with {{key}} replaced
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$site = 'https://sairahuliinfrapvtltd.com/'
$utf8 = New-Object System.Text.UTF8Encoding $false
function Read-Text($p) { [IO.File]::ReadAllText($p, $utf8) }

. "$root\_src\icons.ps1"   # defines $Icons hashtable

function Expand-Includes([string]$html) {
  for ($pass = 0; $pass -lt 3; $pass++) {
    $html = [regex]::Replace($html, '<!--\s*include:([\w-]+)((?:\s+[\w-]+="[^"]*")*)\s*-->', {
      param($m)
      $part = Read-Text "$root\_src\partials\$($m.Groups[1].Value).html"
      foreach ($a in [regex]::Matches($m.Groups[2].Value, '([\w-]+)="([^"]*)"')) {
        $part = $part.Replace("{{$($a.Groups[1].Value)}}", $a.Groups[2].Value)
      }
      return ([regex]::Replace($part, '\{\{(?!i:)[\w-]+\}\}', ''))
    })
  }
  return $html
}
function Expand-Icons([string]$html) {
  return [regex]::Replace($html, '\{\{i:([\w-]+)\}\}', {
    param($m)
    $k = $m.Groups[1].Value
    if (-not $Icons.ContainsKey($k)) { throw "Unknown icon: $k" }
    return $Icons[$k]
  })
}

$head = Read-Text "$root\_src\partials\head.html"
$header = Read-Text "$root\_src\partials\header.html"
$footer = Read-Text "$root\_src\partials\footer.html"
$urls = @()

Get-ChildItem "$root\_src\pages\*.html" | ForEach-Object {
  $src = Read-Text $_.FullName
  $meta = @{}
  foreach ($k in 'title', 'description', 'bodyclass', 'nav', 'og', 'robots') {
    $m = [regex]::Match($src, "<!--\s*$k\s*:\s*(.*?)\s*-->")
    $meta[$k] = if ($m.Success) { $m.Groups[1].Value } else { '' }
    $src = [regex]::Replace($src, "<!--\s*$k\s*:.*?-->\r?\n?", '')
  }
  $name = $_.Name
  $path = if ($name -eq 'index.html') { '' } else { $name }
  $og = if ($meta.og) { $meta.og } else { 'assets/img/villa-crafted-with-class.jpg' }

  $h = $head.Replace('{{title}}', $meta.title).Replace('{{description}}', $meta.description).Replace('{{bodyclass}}', $meta.bodyclass)
  $h = $h.Replace('{{canonical}}', $site + $path).Replace('{{og}}', $site + $og)
  $hd = $header
  if ($meta.nav) { $hd = $hd.Replace("data-nav=""$($meta.nav)""", "data-nav=""$($meta.nav)"" aria-current=""page""") }

  $page = $h + $hd + "`n" + $src.Trim() + "`n" + $footer
  $page = Expand-Icons (Expand-Includes $page)
  # BreadcrumbList structured data from the visible breadcrumb, unless the page already has one
  $cm = [regex]::Match($page, '<nav class="crumbs"[^>]*>(.*?)</nav>', 'Singleline')
  if ($cm.Success -and $page -notmatch 'BreadcrumbList') {
    $items = @(); $pos = 1
    foreach ($m in [regex]::Matches($cm.Groups[1].Value, '<a href="([^"]*)">(.*?)</a>|<span aria-current="page">(.*?)</span>')) {
      if ($m.Groups[1].Success) {
        $href = $m.Groups[1].Value; $label = $m.Groups[2].Value
        $url = if ($href -eq './') { $site } else { $site + $href }
      } else { $label = $m.Groups[3].Value; $url = $site + $path }
      $label = [System.Net.WebUtility]::HtmlDecode(($label -replace '<[^>]+>', '')).Trim()
      $items += '{"@type":"ListItem","position":' + $pos + ',"name":' + (ConvertTo-Json $label) + ',"item":"' + $url + '"}'
      $pos++
    }
    $ld = "    <script type=""application/ld+json"">{""@context"":""https://schema.org"",""@type"":""BreadcrumbList"",""itemListElement"":[" + ($items -join ',') + "]}</script>`n  </main>"
    $page = ([regex]'\s*</main>').Replace($page, "`n" + $ld, 1)
  }
  # 404 can be served from any depth, so anchor its relative URLs to the site root
  if ($name -eq '404.html') { $page = $page.Replace('<head>', "<head>`n  <base href=""/"">").Replace('<meta name="description"', '<meta name="robots" content="noindex"><meta name="description"') }
  if ($meta.robots) { $page = $page.Replace('<meta name="description"', "<meta name=""robots"" content=""$($meta.robots)"">`n  <meta name=""description""") }
  [IO.File]::WriteAllText("$root\$name", $page, $utf8)
  if ($name -ne '404.html' -and $meta.robots -notmatch 'noindex') { $urls += $site + $path }
  Write-Host "built $name"
}

# sitemap.xml
$today = (Get-Date).ToString('yyyy-MM-dd')
$xml = "<?xml version=""1.0"" encoding=""UTF-8""?>`n<urlset xmlns=""http://www.sitemaps.org/schemas/sitemap/0.9"">`n"
foreach ($u in $urls) { $xml += "  <url><loc>$u</loc><lastmod>$today</lastmod></url>`n" }
$xml += "</urlset>`n"
[IO.File]::WriteAllText("$root\sitemap.xml", $xml, $utf8)
Write-Host "built sitemap.xml ($($urls.Count) urls)"
