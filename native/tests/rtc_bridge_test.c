/* Exercise the production bridge and libdatachannel configuration without a remote account. */
#include "../rtc_bridge.c"
#include <stdio.h>

int main(void) {
    if(mvo_rtc_abi()!=2)return 1;
    void *handle=mvo_rtc_create("127.0.0.1",0,0);
    if(!handle)return 2;
    int result=0;
    if(mvo_rtc_buffered_amount(handle)!=0 || mvo_rtc_offer(handle)<0)result=3;
    peer *p=acquire(handle);
    if(!p)result=4;
    else {
        rtcReliability reliability={0};
        lock(&p->mutex);int dc=p->dc;unlock(&p->mutex);
        if(rtcGetDataChannelReliability(dc,&reliability)<0 || !reliability.unordered || !reliability.unreliable || reliability.maxRetransmits!=0 || reliability.maxPacketLifeTime!=0)result=5;
        release(p);
    }
    if(mvo_rtc_buffered_amount(handle)<0)result=6;
    mvo_rtc_close(handle);
    if(mvo_rtc_buffered_amount(handle)!=-1)result=7;
    mvo_rtc_close(handle);
    if(result==0)puts("Bridge ABI 2: unordered, zero retransmits, backlog and closed-handle checks passed");
    return result;
}
