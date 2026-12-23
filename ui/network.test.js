import test from 'node:test'
import assert from 'node:assert/strict'
import { ZeroAddress, parseUnits } from 'ethers'
import { automatic, claim, send } from './network.js'

const from='0x'+'1'.repeat(40)
const sp={chainId:78756, token:ZeroAddress, symbol:'USDSP', address:'0x'+'2'.repeat(40), amount:'10.60',expiresAt:Date.now()+60000}
const bsc={...sp,chainId:56,token:'0x55d398326f99059fF775485246999027B3197955',symbol:'USDT'}
const hash='0x'+'a'.repeat(64)
function provider(){
  return {chain:'0x38',added:false,protected:false,async request({method,params}){
    if(method==='eth_chainId') return this.chain
    if(method==='eth_accounts') return [from]
    if(method==='wallet_switchEthereumChain'){
      if(!this.added) throw {code:4902}
      this.chain=params[0].chainId
      return
    }
    if(method==='wallet_addEthereumChain'){
      this.metadata=params[0]
      this.added=true
      return
    }
    assert.equal(method,'eth_sendTransaction')
    assert.ok(this.protected)
    this.tx=params[0]
    return hash
  }}
}
test('add missing SP network, switch and send exact native value',async()=>{
  const w=provider()
  assert.equal(await send(sp,w,from,()=>{},()=>w.protected=true),hash)
  assert.equal(w.chain,'0x133a4')
  assert.deepEqual(w.metadata,{chainId:'0x133a4',chainName:'Stapleport Testnet',
    nativeCurrency:{name:'Stapleport USD',symbol:'USDSP',decimals:18},
    rpcUrls:['https://rpc-test.stapleport.com'],blockExplorerUrls:['https://blockscan-test.stapleport.com']})
  assert.deepEqual(w.tx,{from,to:sp.address,value:'0x'+parseUnits('10.60').toString(16)})
})
test('refuse a chain change during checkout',async()=>{
  const w=provider()
  await assert.rejects(send(sp,w,from,()=>{w.protected=true;w.chain='0x38'},()=>assert.fail('marked without sending')),/Verification failed/)
  assert.equal(w.tx,undefined)
})
test('no faucet or automatic payment on BSC',async()=>{
  await assert.rejects(send(bsc,provider(),from,()=>{}),/Verification failed/)
  await assert.rejects(automatic(bsc,()=>{}),/Verification failed/)
  await assert.rejects(claim(bsc,from),/Verification failed/)
})
