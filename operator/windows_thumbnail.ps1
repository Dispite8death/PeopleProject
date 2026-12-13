# Уменьшает одну переданную через stdin PNG-картинку штатным кодеком Windows.
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName PresentationCore
$bytes = [Convert]::FromBase64String([Console]::In.ReadToEnd())
$source = [IO.MemoryStream]::new($bytes)
$result = [IO.MemoryStream]::new()
try {
    $image = [Windows.Media.Imaging.BitmapImage]::new()
    $image.BeginInit()
    $image.CacheOption = [Windows.Media.Imaging.BitmapCacheOption]::OnLoad
    $width = [Net.IPAddress]::NetworkToHostOrder([BitConverter]::ToInt32($bytes,16))
    $height = [Net.IPAddress]::NetworkToHostOrder([BitConverter]::ToInt32($bytes,20))
    $scale = [Math]::Min(1.0, [Math]::Min(960.0 / $width, 720.0 / $height))
    $image.DecodePixelWidth = [Math]::Max(1, [Math]::Floor($width * $scale))
    $image.StreamSource = $source
    $image.EndInit()
    $encoder = [Windows.Media.Imaging.JpegBitmapEncoder]::new()
    $encoder.QualityLevel = 76
    $encoder.Frames.Add([Windows.Media.Imaging.BitmapFrame]::Create($image))
    $encoder.Save($result)
    [Console]::Out.Write([Convert]::ToBase64String($result.ToArray()))
} finally {
    $result.Dispose()
    $source.Dispose()
}
