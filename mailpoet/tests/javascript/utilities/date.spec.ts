import moment, { Moment } from 'moment';
import { MailPoetDate } from '../../../assets/js/src/date';

describe('MailPoetDate', () => {
  describe('isInFuture', () => {
    let now: Moment | undefined;
    beforeEach(() => {
      now = moment(Date.now());
    });

    it('Should work correctly for present', () => {
      expect(MailPoetDate.isInFuture(now.toISOString(), now)).to.equal(false);
    });

    it('Should work correctly for future dates', () => {
      const tomorrow = now.clone().add(1, 'days').toISOString();

      expect(
        MailPoetDate.isInFuture(
          now.clone().add(1, 'seconds').toISOString(),
          now,
        ),
        '1 second in future',
      ).to.equal(true);
      expect(MailPoetDate.isInFuture(tomorrow, now.valueOf())).to.equal(true);
    });

    it('Should work correctly for past dates ', () => {
      const yesterday = now.clone().add(-1, 'days');

      expect(
        MailPoetDate.isInFuture(
          now.clone().add(-1, 'seconds').toISOString(),
          now,
        ),
        '1 second in the past',
      ).to.equal(false);
      expect(
        MailPoetDate.isInFuture(yesterday.toISOString(), now),
        'yesterday',
      ).to.equal(false);
    });
  });

  describe('site time', () => {
    const globalWithWindow = global as unknown as { window?: unknown };
    let originalWindow: unknown;

    // todayOffset is the offset WordPress reports for the day the page loads.
    const setSite = (timezone: string, todayOffset: string) => {
      globalWithWindow.window = {
        mailpoet_date_timezone: timezone,
        mailpoet_date_offset: todayOffset,
      };
    };

    beforeEach(() => {
      originalWindow = globalWithWindow.window;
    });

    afterEach(() => {
      globalWithWindow.window = originalWindow;
    });

    const conversions: [string, string, string, string, string][] = [
      // [case, time zone, today’s offset, site time, UTC]
      [
        'a November date picked in October',
        'America/New_York',
        '-4',
        '2026-11-10 00:00:00',
        '2026-11-10 05:00:00',
      ],
      [
        'a spring date picked in winter',
        'America/New_York',
        '-5',
        '2027-03-20 08:00:00',
        '2027-03-20 12:00:00',
      ],
      [
        'a date with the same offset as today',
        'America/New_York',
        '-5',
        '2026-12-01 08:00:00',
        '2026-12-01 13:00:00',
      ],
      [
        'the last hour before the clocks go back',
        'America/New_York',
        '-4',
        '2026-11-01 00:30:00',
        '2026-11-01 04:30:00',
      ],
      [
        'the first hour after the clocks go back',
        'America/New_York',
        '-4',
        '2026-11-01 03:00:00',
        '2026-11-01 08:00:00',
      ],
      [
        'a winter date picked in summer, east of UTC',
        'Europe/Prague',
        '2',
        '2026-12-20 09:00:00',
        '2026-12-20 08:00:00',
      ],
      [
        'a summer date picked in winter, east of UTC',
        'Europe/Prague',
        '1',
        '2027-04-05 08:00:00',
        '2027-04-05 06:00:00',
      ],
      [
        'a southern winter date picked in the southern summer',
        'Australia/Sydney',
        '11',
        '2027-06-01 08:00:00',
        '2027-05-31 22:00:00',
      ],
      [
        'a half-hour zone without clock changes',
        'Asia/Kolkata',
        '5.5',
        '2026-11-10 00:00:00',
        '2026-11-09 18:30:00',
      ],
    ];

    conversions.forEach(([name, timezone, todayOffset, siteTime, utc]) => {
      it(`converts ${name} to UTC`, () => {
        setSite(timezone, todayOffset);
        expect(MailPoetDate.toGmtDatetimeString(siteTime)).to.equal(utc);
      });

      it(`shows ${name} in site time`, () => {
        setSite(timezone, todayOffset);
        expect(MailPoetDate.datetimeString(utc)).to.equal(siteTime);
      });
    });

    it('takes the first of two identical times when the clocks go back', () => {
      setSite('America/New_York', '-5');
      expect(MailPoetDate.toGmtDatetimeString('2026-11-01 01:30:00')).to.equal(
        '2026-11-01 05:30:00',
      );
      setSite('Europe/Prague', '1');
      expect(MailPoetDate.toGmtDatetimeString('2026-10-25 02:30:00')).to.equal(
        '2026-10-25 00:30:00',
      );
    });

    it('moves a time the clocks skip to the hour after', () => {
      setSite('America/New_York', '-4');
      expect(MailPoetDate.toGmtDatetimeString('2027-03-14 02:30:00')).to.equal(
        '2027-03-14 07:30:00',
      );
      setSite('Europe/Prague', '2');
      expect(MailPoetDate.toGmtDatetimeString('2027-03-28 02:30:00')).to.equal(
        '2027-03-28 01:30:00',
      );
    });

    it('uses the offset of the formatted date, not of today', () => {
      setSite('America/New_York', '-5');
      expect(
        MailPoetDate.format('2026-07-10 14:00:00', { format: 'Y-m-d H:i' }),
      ).to.equal('2026-07-10 10:00');
    });

    it('gives the same result when one options object is used twice', () => {
      setSite('America/New_York', '-5');
      const options = { format: 'Y-m-d H:i' };
      expect(MailPoetDate.format('2026-07-10 14:00:00', options)).to.equal(
        '2026-07-10 10:00',
      );
      expect(MailPoetDate.format('2026-07-10 14:00:00', options)).to.equal(
        '2026-07-10 10:00',
      );
    });

    it('ignores the milliseconds of a date', () => {
      setSite('America/New_York', '-5');
      expect(
        MailPoetDate.datetimeString(new Date('2026-07-10T14:00:00.500Z')),
      ).to.equal('2026-07-10 10:00:00');
      expect(
        MailPoetDate.toGmtDatetimeString(new Date('2026-07-10T10:00:00.500Z')),
      ).to.equal('2026-07-10 14:00:00');
    });

    // WordPress has no time zone name for a manual UTC offset, and some pages
    // do not give the name at all.
    [{ mailpoet_date_timezone: '' }, {}].forEach((site) => {
      it(`keeps the fixed offset without a named time zone: ${JSON.stringify(
        site,
      )}`, () => {
        globalWithWindow.window = { ...site, mailpoet_date_offset: '-4' };
        expect(
          MailPoetDate.toGmtDatetimeString('2026-11-10 00:00:00'),
        ).to.equal('2026-11-10 04:00:00');
        expect(MailPoetDate.datetimeString('2026-11-10 04:00:00')).to.equal(
          '2026-11-10 00:00:00',
        );
      });
    });

    it('keeps the fixed offset for a time zone the browser does not know', () => {
      setSite('Mars/Olympus_Mons', '2');
      expect(MailPoetDate.toGmtDatetimeString('2026-11-10 00:00:00')).to.equal(
        '2026-11-09 22:00:00',
      );
      expect(MailPoetDate.datetimeString('2026-11-09 22:00:00')).to.equal(
        '2026-11-10 00:00:00',
      );
    });

    it('still reports a missing date as invalid', () => {
      setSite('America/New_York', '-5');
      expect(MailPoetDate.datetimeString(null)).to.equal('Invalid date');
      expect(MailPoetDate.toGmtDatetimeString(null)).to.equal('Invalid date');
    });

    it('lets an explicit offset win over the time zone', () => {
      setSite('America/New_York', '-5');
      expect(
        MailPoetDate.format('2026-07-10 14:00:00', {
          format: 'H:i',
          offset: 0,
        }),
      ).to.equal('14:00');
      expect(
        MailPoetDate.format('2026-07-10 14:00:00', {
          format: 'H:i',
          offset: 2,
        }),
      ).to.equal('16:00');
    });
  });

  describe('compact dates', () => {
    const globalWithWindow = global as unknown as { window?: unknown };
    let originalWindow: unknown;
    let originalNow: typeof Date.now;

    const setSite = (lang: string, timeFormat: string) => {
      globalWithWindow.window = {
        mailpoet_date_timezone: 'America/New_York',
        mailpoet_date_offset: '-5',
        mailpoet_time_format: timeFormat,
        document: { documentElement: { lang } },
      };
    };

    beforeEach(() => {
      originalWindow = globalWithWindow.window;
      originalNow = Date.now;
      // Still December 31, 2026 in New York.
      Date.now = () => Date.UTC(2027, 0, 1, 3);
    });

    afterEach(() => {
      globalWithWindow.window = originalWindow;
      Date.now = originalNow;
    });

    it('leaves the year out for the current year in site time', () => {
      setSite('en-US', 'g:i a');
      expect(MailPoetDate.compact('2026-12-01 13:42:00')).to.equal(
        'Dec 1, 8:42 am',
      );
    });

    it('shows the year when site time is in another year', () => {
      setSite('en-US', 'g:i a');
      expect(MailPoetDate.compact('2026-01-01 04:30:00')).to.equal(
        'Dec 31, 2025, 11:30 pm',
      );
    });

    it('follows the admin language and the time format of the site', () => {
      setSite('de-DE', 'H:i');
      expect(MailPoetDate.compact('2026-03-05 18:42:00')).to.equal(
        '5. März, 13:42',
      );
    });

    it('keeps the Gregorian calendar in every language', () => {
      setSite('th', 'H:i');
      expect(MailPoetDate.compactDay('2025-03-05')).to.contain('2025');
    });

    it('uses the language of the admin, not of the site', () => {
      setSite('en-US', 'H:i');
      (globalWithWindow.window as Window).mailpoet_locale_full = 'de_DE';
      expect(MailPoetDate.compact('2026-03-05 18:42:00')).to.equal(
        'Mar 5, 13:42',
      );
    });

    it('shows the time of another time zone, or site time if unknown', () => {
      setSite('en-US', 'H:i');
      const date = '2026-12-01 18:42:00';
      expect(MailPoetDate.compact(date, 'Asia/Tokyo')).to.equal('Dec 2, 03:42');
      expect(MailPoetDate.compact(date, 'Mars/Base')).to.equal('Dec 1, 13:42');
      expect(MailPoetDate.compact(date, null)).to.equal('Dec 1, 13:42');
    });

    it('shows nothing for an invalid date', () => {
      setSite('en-US', 'H:i');
      expect(MailPoetDate.compact(null)).to.equal('');
      expect(MailPoetDate.compactDay('')).to.equal('');
    });

    it('does not move a picked day to another time zone', () => {
      setSite('en-US', 'g:i a');
      expect(MailPoetDate.compactDay('2026-12-01')).to.equal('Dec 1');
    });
  });
});
