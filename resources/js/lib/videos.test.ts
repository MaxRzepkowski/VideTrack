import { videoEmbedUrl, videoThumbnail } from '@/lib/videos';
import { video } from '@/test/factories';
import type { VideoData } from '@/types/media';
import { describe, expect, it } from 'vitest';

const onSite = (site: VideoData['site']): VideoData => video({ key: 'abc', site });

describe('videos', () => {
    it('plays a video on the site that hosts it', () => {
        expect(videoEmbedUrl(onSite('YouTube'))).toBe('https://www.youtube-nocookie.com/embed/abc?autoplay=1');
        expect(videoEmbedUrl(onSite('Vimeo'))).toBe('https://player.vimeo.com/video/abc?autoplay=1');
    });

    it('has a thumbnail only where the host serves one off a known address', () => {
        expect(videoThumbnail(onSite('YouTube'))).toBe('https://i.ytimg.com/vi/abc/hqdefault.jpg');
        expect(videoThumbnail(onSite('Vimeo'))).toBeNull();
    });
});
