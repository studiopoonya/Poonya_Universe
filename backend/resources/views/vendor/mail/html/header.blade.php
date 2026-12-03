@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<span class="brand-icon">📸</span><span class="brand-name">{!! $slot !!}<span class="brand-tag">Self Photo Studio</span></span>
</a>
</td>
</tr>
